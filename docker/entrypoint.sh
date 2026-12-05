#!/bin/sh
# Prep the app on container start, then hand off to supervisor (the CMD).
set -e
cd /app

# This app requires Postgres + Redis. The shipped .env.example defaults to sqlite/database
# (fine for the framework, wrong here), so force sane defaults unless the operator overrode
# them - a bare `docker run` with DB_HOST + REDIS_HOST then just works.
export DB_CONNECTION="${DB_CONNECTION:-pgsql}"
export SESSION_DRIVER="${SESSION_DRIVER:-redis}"    # no sessions table exists; sessions live in redis
export QUEUE_CONNECTION="${QUEUE_CONNECTION:-redis}"
export CACHE_STORE="${CACHE_STORE:-redis}"
export BROADCAST_CONNECTION="${BROADCAST_CONNECTION:-reverb}"

# .env.example is a development file: APP_ENV=local and APP_DEBUG=true. A container that wasn't
# told otherwise (plain `docker run`, or a compose/Kubernetes definition without the two) must not
# inherit that: in "local" Horizon serves its dashboard and API (queue contents, failed-job traces)
# to anyone without a login, and debug mode answers an error with a full stack trace. So it's
# production with debug off unless you pass APP_ENV / APP_DEBUG to the container yourself.
export APP_ENV="${APP_ENV:-production}"
export APP_DEBUG="${APP_DEBUG:-false}"

# A .env so artisan is happy; real container env vars take precedence over it in Laravel,
# so this only supplies defaults for anything you didn't set.
# It holds APP_KEY, so only root and the mymate group can read it.
if [ ! -f .env ]; then
    cp .env.example .env
    chown root:mymate .env && chmod 640 .env || true
fi

# Self-signed cert for the HTTPS listener, unless you've mounted your own at /etc/mymate/tls.
# Browsers warn once on a self-signed cert; for a trusted one, mount tls.crt/tls.key there or
# terminate TLS at a proxy in front and expose the HTTP port instead.
CERT_DIR=/etc/mymate/tls
if [ ! -s "$CERT_DIR/tls.crt" ] || [ ! -s "$CERT_DIR/tls.key" ]; then
    mkdir -p "$CERT_DIR"
    HOST=$(printf '%s' "${APP_URL:-}" | sed -E 's#^https?://##; s#[:/].*$##')
    [ -z "$HOST" ] && HOST=localhost
    echo "mymate: generating a self-signed TLS certificate for $HOST"
    # An IP address has to go in as an IP SAN: listed as a DNS name it never matches, and
    # browsers and agents reject the certificate.
    case "$HOST" in
        *[!0-9.]*) SAN="DNS:$HOST,DNS:localhost,IP:127.0.0.1" ;;
        *) SAN="IP:$HOST,DNS:localhost,IP:127.0.0.1" ;;
    esac
    openssl req -x509 -newkey rsa:2048 -nodes -days 3650 \
        -keyout "$CERT_DIR/tls.key" -out "$CERT_DIR/tls.crt" \
        -subj "/CN=$HOST" -addext "subjectAltName=$SAN" >/dev/null 2>&1 \
        || echo "mymate: WARNING could not generate a TLS cert - HTTPS may not start"
    chmod 600 "$CERT_DIR/tls.key" 2>/dev/null || true
fi

# Secrets: use the ones you passed in. Otherwise generate them ONCE and keep them in the state
# volume (/var/lib/mymate), so they survive restarts and image upgrades. APP_KEY matters most:
# device credentials are stored encrypted with it, so a fresh key on every start used to leave
# every stored password and community string unreadable after a restart.
STATE_DIR=/var/lib/mymate
mkdir -p "$STATE_DIR" && chmod 700 "$STATE_DIR"
# persisted_secret NAME FILE GENERATOR: export NAME from the env, else from FILE, else generate
# it into FILE. An explicit value always wins (and isn't written anywhere).
persisted_secret() {
    eval "current=\${$1:-}"
    if [ -n "$current" ] && [ "$current" != "change-me" ]; then
        return
    fi
    if [ ! -s "$2" ]; then
        ( umask 077; $3 > "$2.tmp" ) && [ -s "$2.tmp" ] && mv "$2.tmp" "$2"
        echo "mymate: generated $1 and saved it in $2 - keep the mymate-state volume (or set $1) to keep it"
    fi
    export "$1=$(cat "$2")"
}
# A key in a mounted .env counts as passed in (exporting a generated one would override it).
# It's still exported when the environment holds an empty APP_KEY (docker-compose.yml passes
# `${APP_KEY:-}`): an empty variable beats .env in Laravel, so after a restart, with the key
# already written to .env below, every request failed with "No application encryption key".
if { [ -z "${APP_KEY:-}" ] || [ "$APP_KEY" = change-me ]; } && grep -qE '^APP_KEY=base64:.+' .env; then
    export APP_KEY="$(sed -n 's/^APP_KEY=//p' .env | head -n 1)"
else
    persisted_secret APP_KEY "$STATE_DIR/app_key" "php artisan key:generate --show --no-ansi"
fi
persisted_secret REVERB_APP_SECRET "$STATE_DIR/reverb_app_secret" "openssl rand -hex 32"

# `docker compose exec app php artisan ...` (creating the first admin, say) doesn't run through this
# script, so it never sees the exports above: no APP_KEY, and .env.example's sqlite database and
# local/debug mode. Write them into .env as well, which every artisan run reads. A real environment
# variable still wins.
set_dotenv() {
    # sed reads its expression on stdin (`-f -`) rather than as an argument: APP_KEY and the Reverb
    # secret pass through here, and a command line is readable by every user on the Docker host.
    if grep -q "^$1=" .env; then
        printf 's|^%s=.*|%s=%s|\n' "$1" "$1" "$2" | sed -i -f - .env
    else
        printf '%s=%s\n' "$1" "$2" >> .env
    fi
}
for k in APP_ENV APP_DEBUG DB_CONNECTION SESSION_DRIVER QUEUE_CONNECTION CACHE_STORE BROADCAST_CONNECTION APP_KEY REVERB_APP_SECRET; do
    eval "v=\${$k:-}"
    [ -n "$v" ] && set_dotenv "$k" "$v"
done

# Wait for Postgres before migrating.
DB_HOST="${DB_HOST:-postgres}"; DB_PORT="${DB_PORT:-5432}"; DB_USERNAME="${DB_USERNAME:-mymate}"
echo "mymate: waiting for postgres at ${DB_HOST}:${DB_PORT} ..."
i=0
until pg_isready -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USERNAME" >/dev/null 2>&1; do
    i=$((i + 1))
    if [ "$i" -gt 60 ]; then echo "mymate: postgres still not ready after 2m, carrying on"; break; fi
    sleep 2
done

# Migrations run here, before supervisord starts php-fpm/horizon/loop below (via `exec "$@"`),
# so on `docker compose pull && up -d` the new code always meets the new schema.
php artisan migrate --force || echo "mymate: migrate failed - will retry next boot"
# Drop stale compiled config/views/events - the storage volume persists these across image
# versions, so an upgrade could otherwise render a Blade view compiled against the old build.
php artisan config:clear >/dev/null 2>&1 || true
php artisan view:clear >/dev/null 2>&1 || true
php artisan event:clear >/dev/null 2>&1 || true

# Backup engine (Rusted): generate a config with its own token on first start, init the
# db + git backup repo, and point My Mate at it so backups just work. Mount /etc/rusted and
# /var/lib/rusted as volumes to keep the token + captured configs across container recreation
# (otherwise a fresh token is generated each start - harmless, My Mate is re-pointed below).
if [ -x /usr/local/bin/rusted ]; then
    if [ ! -f /etc/rusted/config.toml ]; then
        echo "mymate: initialising the Rusted backup engine"
        rusted config init --global --data-dir /var/lib/rusted >/dev/null 2>&1 || true
        # Rusted defaults to :8080 (taken by Reverb here) - bind loopback:8410 instead.
        sed -i 's|^api_addr[[:space:]]*=.*|api_addr  = "127.0.0.1:8410"|' /etc/rusted/config.toml 2>/dev/null || true
        rusted --config /etc/rusted/config.toml init >/dev/null 2>&1 || true
    fi
    # My Mate runs SSH commands through Rusted's execute API, which is off unless api_exec = true.
    # Add it to new and existing configs, but leave an api_exec line that's already set alone.
    if [ -f /etc/rusted/config.toml ] && ! grep -qE '^[[:space:]]*api_exec[[:space:]]*=' /etc/rusted/config.toml; then
        printf '\n# Lets My Mate run SSH commands on devices through the API.\napi_exec = true\n' >> /etc/rusted/config.toml
    fi
    # Always re-point My Mate at the current token so the two never drift apart.
    php artisan mymate:backup:configure --url http://127.0.0.1:8410 --from-rusted /etc/rusted/config.toml >/dev/null 2>&1 \
        || echo "mymate: backup engine not auto-configured - set it in Settings"
fi

# CMR controller (cmr-ctrl): an admin token kept in its state volume next to the identity key the
# devices pin, then point My Mate at it. Mount /var/lib/mymate-cmr to keep the fingerprint across
# container recreation - otherwise every paired device has to be re-pointed.
if [ -x /usr/local/bin/cmr-ctrl ]; then
    if [ ! -s /var/lib/mymate-cmr/admin.token ]; then
        (umask 077; head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n' > /var/lib/mymate-cmr/admin.token)
    fi
    php artisan mymate:cmr:configure --url http://127.0.0.1:8411 --token-file /var/lib/mymate-cmr/admin.token >/dev/null 2>&1 \
        || echo "mymate: CMR controller not auto-configured - set it in Settings"
fi

# Everything runs as mymate (docker/supervisord.conf). Hand it what it writes on every start, after
# the root-run artisan calls above, so a log file they created can't lock the services out, and so
# volumes from older images (owned by www-data) are taken over on upgrade.
chown -R mymate:mymate storage bootstrap/cache 2>/dev/null || true
[ -d /etc/rusted ] && chown -R mymate:mymate /etc/rusted /var/lib/rusted 2>/dev/null || true
[ -d /var/lib/mymate-cmr ] && chown -R mymate:mymate /var/lib/mymate-cmr 2>/dev/null || true

echo "mymate: starting services"
exec "$@"
