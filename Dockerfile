# My Mate - all-in-one application image (web UI + engine daemons).
#
# Runs php-fpm + nginx + the background daemons (loop, Horizon, Reverb, scheduler, the
# remote-agent hub) under supervisor. PostgreSQL and Redis are NOT in here - point the
# container at them with env vars (see docker-compose.yml for a ready-to-run stack).
#
# Build:  docker build -t athenanetworks/mymate:1.0.0 .
# Run:    docker compose up      (brings up postgres + redis + this image)

# --- 1. frontend assets ------------------------------------------------------
FROM docker.io/library/node:20-slim AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY resources ./resources
COPY public ./public
COPY vite.config.ts tsconfig.json ./
# A fallback Pusher-protocol app key for the SPA. The page normally hands the browser the key the
# server runs with (the mymate:reverb-key meta tag), so a REVERB_APP_KEY set at runtime is what's
# used; this only applies to a page without that tag.
ARG VITE_REVERB_APP_KEY=mymate
RUN VITE_REVERB_APP_KEY="$VITE_REVERB_APP_KEY" npx vite build

# --- 2. fping 5.5 (JSON output; distro packages are too old) -----------------
FROM docker.io/library/debian:bookworm-slim AS fping
RUN apt-get update && apt-get install -y --no-install-recommends \
        build-essential autoconf automake libtool curl ca-certificates \
    && curl -fsSL https://github.com/schweikert/fping/releases/download/v5.5/fping-5.5.tar.gz | tar xz \
    && cd fping-5.5 && ./configure --prefix=/usr/local && make && make install

# --- 2b. rusted backup engine (Go; the 1.26 toolchain is auto-fetched) --------
FROM docker.io/library/golang:1.24-bookworm AS rusted
RUN apt-get update && apt-get install -y --no-install-recommends git ca-certificates
# Clone the pinned rusted release (deploy/rusted/VERSION, shared with build-rusted.sh). COPYing
# the pin first makes it part of the layer cache key: a bumped version rebuilds, an unchanged one
# reuses correctly. Cloning a moving `main` here let the build cache silently ship a stale engine
# in every 1.7.x image - the MikroTik empty-config fix never made it into them (GitHub #41).
COPY deploy/rusted/VERSION /rusted-version
RUN git clone --depth 1 --branch "$(tr -d '[:space:]' < /rusted-version)" https://github.com/JoshFinlayAU/rusted.git /src
WORKDIR /src
RUN CGO_ENABLED=0 GOTOOLCHAIN=auto go build -trimpath -o /rusted ./cmd/rusted

# --- 2c. CMR controller (cmr-ctrl): the pinned release binary, checksum-verified ---------------
FROM docker.io/library/debian:bookworm-slim AS cmr
RUN apt-get update && apt-get install -y --no-install-recommends curl ca-certificates
COPY deploy/cmr /cmr
RUN ARCH="$(dpkg --print-architecture)" OUT=/cmr-ctrl bash /cmr/fetch-cmr.sh

# --- 2d. resvg (SVG to PNG, for the graphs in alert emails): pinned release, checksum-verified --
FROM docker.io/library/debian:bookworm-slim AS resvg
RUN apt-get update && apt-get install -y --no-install-recommends curl ca-certificates
COPY deploy/resvg /resvg-src
RUN ARCH="$(dpkg --print-architecture)" OUT=/resvg bash /resvg-src/fetch-resvg.sh

# --- 3. composer (named stage so `COPY --from=composer` works everywhere) -----
FROM docker.io/library/composer:2 AS composer

# --- 4. runtime --------------------------------------------------------------
# Pinned to a patch release, not the floating 8.4 tag: a builder with a stale cached base
# would otherwise ship an old PHP. 8.4.27 fixes CVE-2026-109618 / CVE-2026-109619 (RCE).
FROM docker.io/library/php:8.4.27-fpm-bookworm AS runtime

# Debian's security updates first (the base image can trail them, eg libbrotli1 in GitHub #114),
# then the servers we run under supervisor (openssl, for the self-signed HTTPS cert, is already
# in the base image). mtr-tiny backs the live device trace and the Tools traceroute - the
# distro package is fine here (unlike fping we need no particular version), and its mtr-packet
# helper ships with cap_net_raw so traces work without extra privileges. iputils-ping backs
# the Tools ping (the slim base image has no ping). fonts-dejavu-core is for the text on the
# graphs in alert emails.
RUN apt-get update \
    && apt-get upgrade -y --no-install-recommends \
    && apt-get install -y --no-install-recommends \
        nginx supervisor tini postgresql-client procps libcap2-bin ca-certificates git mtr-tiny iputils-ping fonts-dejavu-core \
    && rm -rf /var/lib/apt/lists/*

# Every My Mate process (php-fpm, Horizon, Reverb, the loop, the scheduler, the agent hub, and the
# Rusted and CMR sidecars) runs as `mymate`, never root. A fixed UID/GID keeps the named volumes'
# ownership stable across image rebuilds. nginx keeps its own www-data workers.
RUN groupadd --system --gid 990 mymate \
    && useradd --system --uid 990 --gid mymate --home-dir /app --no-create-home \
        --shell /usr/sbin/nologin --comment "My Mate" mymate

# PHP extensions via the maintained installer - it pulls the right C libraries, builds redis
# from source (pecl.php.net is flaky), and cleans up build deps so the image stays lean.
ADD https://github.com/mlocati/docker-php-extension-installer/releases/latest/download/install-php-extensions /usr/local/bin/
RUN chmod +x /usr/local/bin/install-php-extensions \
    && install-php-extensions pdo_pgsql pgsql pdo_mysql gd zip intl bcmath sockets pcntl snmp sodium

# phpredis straight from its GitHub release - pecl.php.net is unreachable from some build
# networks, so don't depend on it.
ADD https://github.com/phpredis/phpredis/archive/refs/tags/6.1.0.tar.gz /tmp/phpredis.tar.gz
RUN apt-get update && apt-get install -y --no-install-recommends $PHPIZE_DEPS \
    && tar -xzf /tmp/phpredis.tar.gz -C /tmp \
    && cd /tmp/phpredis-6.1.0 && phpize && ./configure && make -j"$(nproc)" && make install \
    && docker-php-ext-enable redis && cd / && rm -rf /tmp/phpredis* \
    && apt-get purge -y $PHPIZE_DEPS && rm -rf /var/lib/apt/lists/* \
    && php -m | grep -qi '^redis$'

COPY --from=composer /usr/bin/composer /usr/bin/composer

WORKDIR /app

# Vendor first (cached until composer files change).
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction

# App source, then finish the autoloader + package manifest with all extensions present.
COPY . .
RUN composer dump-autoload --optimize --no-dev \
    && php artisan package:discover --ansi

# Built assets + fping.
COPY --from=assets /app/public/build ./public/build
COPY --from=fping /usr/local/sbin/fping /usr/local/sbin/fping
RUN setcap cap_net_raw+ep /usr/local/sbin/fping
COPY --from=resvg /resvg /usr/local/bin/resvg

# Rusted backup engine + its data dirs (the entrypoint generates the config on first start).
COPY --from=rusted /rusted /usr/local/bin/rusted
RUN mkdir -p /var/lib/rusted/backups /etc/rusted \
    && chown -R mymate:mymate /var/lib/rusted /etc/rusted

# CMR controller + its state dir (identity key, registry, admin token - the entrypoint makes them).
COPY --from=cmr /cmr-ctrl /usr/local/bin/cmr-ctrl
RUN mkdir -p /var/lib/mymate-cmr && chown mymate:mymate /var/lib/mymate-cmr && chmod 0700 /var/lib/mymate-cmr

# Container config + entrypoint.
COPY docker/nginx.conf /etc/nginx/nginx.conf
COPY docker/php-uploads.ini /usr/local/etc/php/conf.d/zz-mymate-uploads.ini
COPY docker/php-fpm-pool.conf /usr/local/etc/php-fpm.d/zz-mymate.conf
COPY docker/supervisord.conf /etc/supervisor/conf.d/mymate.conf
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh \
    && mkdir -p storage/logs storage/framework/cache/data storage/framework/sessions \
        storage/framework/views bootstrap/cache \
    && chown -R mymate:mymate storage bootstrap/cache

EXPOSE 80 5514/udp 5514/tcp
ENTRYPOINT ["/usr/bin/tini", "--", "/usr/local/bin/entrypoint.sh"]
CMD ["supervisord", "-c", "/etc/supervisor/conf.d/mymate.conf"]
