#!/usr/bin/env bash
#
# Provision the Rusted config-backup engine for My Mate and wire My Mate up to it, so
# device backups work out of the box. Idempotent - safe to re-run. Needs root (or sudo).
#
# The rusted binary is resolved in this order:
#   1. an already-installed /usr/local/bin/rusted
#   2. $RUSTED_BIN            - a prebuilt binary to install (what the packages ship)
#   3. build from $RUSTED_SRC - a rusted source checkout (needs Go 1.26+)
#
# After provisioning it reads the generated API token back out of the config and saves it
# into My Mate (encrypted), so no manual Settings step is needed.
#
# Env knobs: RUSTED_PORT (default 8410), APP_DIR (default /opt/mymate),
#            APP_USER (user to run artisan as; default: mymate if it exists, else the owner
#            of APP_DIR).
set -euo pipefail

RUSTED_PORT="${RUSTED_PORT:-8410}"
RUSTED_ADDR="127.0.0.1:${RUSTED_PORT}"
APP_DIR="${APP_DIR:-/opt/mymate}"
BIN=/usr/local/bin/rusted
CONFIG=/etc/rusted/config.toml
DATA=/var/lib/rusted

SUDO=""; [ "$(id -u)" -eq 0 ] || SUDO=sudo
say() { printf '\033[36m==>\033[0m %s\n' "$*"; }

# Run a command as the app user. When we're root, $SUDO is empty, so `$SUDO -u user cmd`
# would leave a dangling `-u` (bash then runs `-u` as a command). Drop privileges with
# runuser instead; it's from util-linux (always present) but lives in sbin, which isn't
# always on PATH, so resolve it explicitly. Only reach for sudo -u when we aren't root.
run_as_app() {
    if [ -n "$SUDO" ]; then
        $SUDO -u "$APP_USER" "$@"
        return
    fi
    local ru
    ru="$(command -v runuser || true)"
    [ -n "$ru" ] || { for c in /usr/sbin/runuser /sbin/runuser; do [ -x "$c" ] && ru="$c" && break; done; }
    if [ -n "$ru" ]; then
        "$ru" -u "$APP_USER" -- "$@"
    else
        # Fallback: su with a properly-quoted command string.
        su -s /bin/sh "$APP_USER" -c "$(printf '%q ' "$@")"
    fi
}

# --- 1. binary ---------------------------------------------------------------
if [ -x "$BIN" ]; then
    say "rusted already installed at $BIN"
elif [ -n "${RUSTED_BIN:-}" ] && [ -f "${RUSTED_BIN:-}" ]; then
    say "Installing bundled rusted binary"
    $SUDO install -Dm0755 "$RUSTED_BIN" "$BIN"
elif [ -n "${RUSTED_SRC:-}" ] && [ -d "${RUSTED_SRC:-}" ]; then
    say "Building rusted from source ($RUSTED_SRC)"
    command -v go >/dev/null 2>&1 || { echo "error: Go toolchain needed to build rusted" >&2; exit 1; }
    tmp="$(mktemp)"
    ( cd "$RUSTED_SRC" && CGO_ENABLED=0 GOTOOLCHAIN=auto go build -o "$tmp" ./cmd/rusted )
    $SUDO install -Dm0755 "$tmp" "$BIN"
    rm -f "$tmp"
else
    echo "error: no rusted binary. Set RUSTED_BIN=<prebuilt> or RUSTED_SRC=<checkout>." >&2
    exit 1
fi

# --- 2. dedicated user + data dirs ------------------------------------------
if ! id rusted >/dev/null 2>&1; then
    say "Creating the rusted system user"
    $SUDO useradd --system --home "$DATA" --shell /usr/sbin/nologin rusted
fi
$SUDO mkdir -p "$DATA/backups" /etc/rusted

# --- 3. config (generated once, then left alone) ----------------------------
if [ ! -f "$CONFIG" ]; then
    say "Generating config with a random API token + secret"
    $SUDO "$BIN" config init --global --data-dir "$DATA"
    # Rusted defaults to :8080 which clashes with Reverb - bind loopback:8410 instead.
    $SUDO sed -i "s|^api_addr\s*=.*|api_addr  = \"${RUSTED_ADDR}\"|" "$CONFIG"
else
    say "Config already at $CONFIG (leaving it untouched)"
fi
# My Mate runs SSH commands through Rusted's execute API, which Rusted keeps off unless
# api_exec = true. Add it to new and existing configs alike (upgrades included), but leave an
# api_exec line someone has already set alone, so an explicit "false" sticks. The config is
# flat key = value, so appending is safe. The API stays loopback-only behind the token.
if ! $SUDO grep -qE '^\s*api_exec\s*=' "$CONFIG"; then
    say "Enabling Rusted's command execution API (api_exec = true)"
    printf '\n# Lets My Mate run SSH commands on devices through the API.\napi_exec = true\n' \
        | $SUDO tee -a "$CONFIG" >/dev/null
fi

# --- 4. init db + backup git repo, then hand ownership to the rusted user ----
say "Initialising database + backup git repository"
$SUDO "$BIN" --config "$CONFIG" init || true
$SUDO chown -R rusted:rusted "$DATA"
$SUDO chown root:rusted "$CONFIG"
$SUDO chmod 640 "$CONFIG"

# --- 5. service --------------------------------------------------------------
if command -v systemctl >/dev/null 2>&1; then
    say "Installing + starting the rusted-api service"
    $SUDO install -m0644 "$APP_DIR/deploy/rusted/rusted-api.service" /etc/systemd/system/rusted-api.service
    $SUDO systemctl daemon-reload
    $SUDO systemctl enable rusted-api
    # restart, not `enable --now`: on a package upgrade the service is already running the
    # previous binary, and `--now` leaves it running until the next reboot (GitHub #41).
    $SUDO systemctl restart rusted-api
else
    say "No systemd here - start rusted yourself: $BIN --config $CONFIG serve"
fi

# --- 6. health check ---------------------------------------------------------
for i in $(seq 1 10); do
    if curl -fsS "http://${RUSTED_ADDR}/healthz" >/dev/null 2>&1; then
        say "Rusted is healthy on http://${RUSTED_ADDR}"
        break
    fi
    sleep 1
    [ "$i" -eq 10 ] && { echo "error: rusted did not answer /healthz on ${RUSTED_ADDR}" >&2; exit 1; }
done

# --- 7. wire My Mate up to it (saves the token into My Mate, encrypted) ------
# Read the token as root (the config is root:rusted 640, so the app user can't) and
# hand it to artisan run as the app user - the app user never needs to read /etc/rusted.
if [ -f "$APP_DIR/artisan" ]; then
    if [ -z "${APP_USER:-}" ]; then
        if id mymate >/dev/null 2>&1; then APP_USER=mymate; else APP_USER="$(stat -c '%U' "$APP_DIR")"; fi
    fi
    TOKEN="$($SUDO grep -oP '^\s*api_token\s*=\s*"\K[^"]+' "$CONFIG" || true)"
    if [ -n "$TOKEN" ]; then
        say "Configuring My Mate to use it (as ${APP_USER})"
        # In a file, not as an argument: a command line is readable by every local user (ps,
        # /proc/<pid>/cmdline) for as long as the command runs, and whoever holds this token can
        # run SSH commands on every backed-up device. The file carries the one api_token line
        # (not the rest of the config, which has Rusted's encryption secret). mktemp creates it
        # 0600; it is written while still root's, then handed to the app user to read, and
        # removed however this script ends. /tmp by name rather than $TMPDIR, which can be a
        # directory private to root that the app user couldn't reach into.
        TOKEN_TMP="$($SUDO mktemp /tmp/mymate-rusted-token.XXXXXX)"
        trap '$SUDO rm -f "$TOKEN_TMP" || true' EXIT
        printf 'api_token = "%s"\n' "$TOKEN" | $SUDO tee "$TOKEN_TMP" >/dev/null
        $SUDO chown "$APP_USER" "$TOKEN_TMP"
        run_as_app php "$APP_DIR/artisan" mymate:backup:configure \
            --url "http://${RUSTED_ADDR}" --from-rusted "$TOKEN_TMP"
    else
        echo "warning: couldn't read api_token from $CONFIG - set it in Settings manually." >&2
    fi
fi

say "Done. Device backups are ready - enable them per device in the inspector."
