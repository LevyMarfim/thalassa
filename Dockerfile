# syntax=docker/dockerfile:1
# Bleeding edge: PHP 8.6 + FrankenPHP 1 on Debian trixie.
ARG PHP_VERSION=8.6
ARG FRANKENPHP_VERSION=1
ARG COMPOSER_VERSION=2

FROM composer:${COMPOSER_VERSION} AS composer

FROM dunglas/frankenphp:${FRANKENPHP_VERSION}-php${PHP_VERSION}-trixie AS app

WORKDIR /app

# pdo_pgsql: Postgres / intl: pt_BR + en_US money/date formatting
# opcache + apcu: prod cache / pcntl: messenger:consume / zip: composer
# APCu 5.1.28 does not build on PHP 8.6. Pin the 5.1.29 release commit until
# the tag exists; see https://github.com/krakjoe/apcu/issues/634.
RUN install-php-extensions \
    krakjoe/apcu@66300e28647c16fef7672a5add532f4262b23a75 \
    intl \
    mbstring \
    opcache \
    pcntl \
    pdo_pgsql \
    zip

# pg_dump/pg_restore/psql for the full database backup and restore. Debian trixie ships client 17,
# while the database image defaults to PostgreSQL 18 and pg_dump refuses a
# newer server. Bump PG_CLIENT_VERSION when the server default changes.
ARG PG_CLIENT_VERSION=18

RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates curl gnupg \
    && install -d /usr/share/postgresql-common/pgdg \
    && curl -fsSL https://www.postgresql.org/media/keys/ACCC4CF8.asc \
        -o /usr/share/postgresql-common/pgdg/apt.postgresql.org.asc \
    && echo "deb [signed-by=/usr/share/postgresql-common/pgdg/apt.postgresql.org.asc] https://apt.postgresql.org/pub/repos/apt trixie-pgdg main" \
        > /etc/apt/sources.list.d/pgdg.list \
    && apt-get update \
    && apt-get install -y --no-install-recommends "postgresql-client-${PG_CLIENT_VERSION}" \
    && apt-get purge -y --auto-remove curl gnupg \
    && rm -rf /var/lib/apt/lists/*

# Reuse one kernel (and one DBAL connection) per worker thread instead of
# cloning it per request; see the note in compose.yaml.
ENV APP_ENV=prod \
    FRANKENPHP_CONFIG="worker ./public/index.php" \
    FRANKENPHP_RESET_KERNEL=0 \
    SERVER_NAME=:80

# PHP overrides (memory_limit) for the workers. Dev bind-mounts this same file
# from compose.override.yaml so the limit applies without rebuilding the image.
COPY docker/php/thalassa.ini /usr/local/etc/php/conf.d/zz-thalassa.ini

COPY --from=composer /usr/bin/composer /usr/bin/composer
COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint

ENTRYPOINT ["docker-entrypoint"]
CMD ["--config", "/etc/frankenphp/Caddyfile", "--adapter", "caddyfile"]

COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-cache --no-dev --no-interaction --no-scripts --prefer-dist

COPY . .
RUN rm -f .env.dev .env.test \
    && composer dump-autoload --classmap-authoritative --no-dev \
    && php bin/console importmap:install --no-interaction \
    && php bin/console assets:install public --no-interaction

# Production cache is warmed at container start (see docker-entrypoint.sh) so
# the real APP_SECRET / DATABASE_URL from the runtime environment are used,
# never build-time placeholders.
