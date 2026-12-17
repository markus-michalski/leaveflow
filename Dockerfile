# syntax=docker/dockerfile:1.9

# --- Base stage ---------------------------------------------------------
# FrankenPHP (Caddy + PHP in one image). Pinned to 1.x on PHP 8.4.
FROM dunglas/frankenphp:1-php8.4 AS base

ARG USER_ID=1000
ARG GROUP_ID=1000

# Install system packages needed for runtime + PHP extensions.
RUN apt-get update && apt-get install -y --no-install-recommends \
        git \
        unzip \
        acl \
        ca-certificates \
    && rm -rf /var/lib/apt/lists/*

# install-php-extensions ships with the image.
# gd is required by endroid/qr-code (2FA setup QR generation) and dompdf
# (PDF logo embedding); both ship since Phase 10.5 / 10.6 and would 500
# without it on a fresh container. mbstring / fileinfo are pulled by the
# Symfony Validator + UploadedFile guess for logo uploads.
RUN install-php-extensions \
        pdo_mysql \
        intl \
        zip \
        pcntl \
        opcache \
        apcu \
        gd \
        mbstring \
        fileinfo \
        ldap

# Composer from the official image.
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Create a non-root user matching the host UID/GID so files created inside
# the container are owned by the host user (no permission friction).
RUN groupadd --gid "${GROUP_ID}" app \
    && useradd --uid "${USER_ID}" --gid app --shell /bin/bash --create-home app \
    && mkdir -p /app /data/caddy /config/caddy \
    && chown -R app:app /app /data/caddy /config/caddy

WORKDIR /app

# Copy FrankenPHP configuration.
COPY --chown=app:app frankenphp/Caddyfile /etc/caddy/Caddyfile
COPY --chown=app:app frankenphp/conf.d/app.ini $PHP_INI_DIR/conf.d/
COPY --chown=app:app frankenphp/docker-entrypoint.sh /usr/local/bin/docker-entrypoint
RUN chmod +x /usr/local/bin/docker-entrypoint

ENTRYPOINT ["docker-entrypoint"]
CMD ["frankenphp", "run", "--config", "/etc/caddy/Caddyfile"]

# --- Development stage --------------------------------------------------
FROM base AS dev

# Pcov for fast code coverage. Xdebug optional — enable via XDEBUG_MODE env.
RUN install-php-extensions pcov xdebug \
    && echo "xdebug.mode=off" > $PHP_INI_DIR/conf.d/99-xdebug-default.ini

# Load-order: PHP scans conf.d/ alphabetically. `zz-` prefix ensures
# dev overrides win over base `app.ini` (without this, validate_timestamps=0
# from the base config clobbers validate_timestamps=1 → stale opcache).
COPY --chown=app:app frankenphp/conf.d/zz-app.dev.ini $PHP_INI_DIR/conf.d/

# APP_ENV is set via compose.yaml, not baked into the image,
# so PHPUnit's phpunit.dist.xml <server> override works.
ENV XDEBUG_MODE=off

USER app

# --- Baked application stages (stage, prod) -----------------------------
# Both stages bake the code, the Composer dependencies and the compiled
# assets into the image. They run as root: FrankenPHP binds ports 80/443,
# and compose.prod.yaml drops every capability except NET_BIND_SERVICE.
# Without CAP_DAC_OVERRIDE root can only write what root owns, so /app,
# everything below it, /data/caddy and /config/caddy are root-owned, and so
# are the entrypoint and the server configuration: a process with a lower
# privilege level cannot change what root runs at the next start.
#
# Layer order: composer.json/lock first, so a code change does not throw
# away the vendor layer. Composer packages and the Tailwind binary live in
# BuildKit cache mounts and never end up in the image.
#
# The build steps boot the kernel. The kernel refuses to boot without
# APP_SECRET (AppSecretGuard) in every environment, so they get a throwaway
# value. It is exported inside the RUN shell only: it is not an image
# ENV and `composer dump-env` runs before it is set, so the runtime value
# still has to come from the environment.

# --- Staging stage ----------------------------------------------------
# Like prod, but with dev dependencies and APP_ENV=dev (web profiler,
# debug toolbar). No source mount: what was built is what runs.
FROM base AS stage

ENV APP_ENV=dev

COPY composer.json composer.lock symfony.lock ./
RUN --mount=type=cache,target=/tmp/composer-cache \
    COMPOSER_CACHE_DIR=/tmp/composer-cache COMPOSER_ALLOW_SUPERUSER=1 \
    composer install --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress

COPY . .

RUN --mount=type=cache,target=/app/var/tailwind \
    set -eux; \
    export COMPOSER_ALLOW_SUPERUSER=1; \
    composer dump-autoload --optimize; \
    composer dump-env dev; \
    export APP_SECRET=build-only-not-used-at-runtime; \
    php bin/console assets:install public; \
    php bin/console importmap:install; \
    php bin/console tailwind:build --minify; \
    php bin/console asset-map:compile; \
    php bin/console cache:warmup; \
    mkdir -p var/log var/share; \
    chown -R root:root /data/caddy /config/caddy; \
    chown root:root /app /usr/local/bin/docker-entrypoint /etc/caddy/Caddyfile "$PHP_INI_DIR/conf.d/app.ini"

# --- Production stage ---------------------------------------------------
FROM base AS prod

ENV APP_ENV=prod
ENV APP_DEBUG=0

COPY composer.json composer.lock symfony.lock ./
RUN --mount=type=cache,target=/tmp/composer-cache \
    COMPOSER_CACHE_DIR=/tmp/composer-cache COMPOSER_ALLOW_SUPERUSER=1 \
    composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress

COPY . .

RUN --mount=type=cache,target=/app/var/tailwind \
    set -eux; \
    export COMPOSER_ALLOW_SUPERUSER=1; \
    composer dump-autoload --no-dev --classmap-authoritative; \
    composer dump-env prod; \
    export APP_SECRET=build-only-not-used-at-runtime; \
    php bin/console assets:install public; \
    php bin/console importmap:install; \
    php bin/console tailwind:build --minify; \
    php bin/console asset-map:compile; \
    php bin/console cache:warmup; \
    mkdir -p var/log var/share; \
    chown -R root:root /data/caddy /config/caddy; \
    chown root:root /app /usr/local/bin/docker-entrypoint /etc/caddy/Caddyfile "$PHP_INI_DIR/conf.d/app.ini"
