#!/bin/sh
# Warms the prod cache with the *runtime* environment (real APP_SECRET, real
# DATABASE_URL) and then hands over to the stock FrankenPHP entrypoint, which
# turns ["--config", ...] into "frankenphp run --config ...".
set -e

if [ "${APP_ENV:-dev}" = "prod" ]; then
    if [ -z "${APP_SECRET:-}" ]; then
        echo "APP_SECRET must be set when APP_ENV=prod." >&2
        exit 1
    fi

    case "${DATABASE_URL:-}" in
        *://*:thalassa@*|*://*:@*)
            echo "Refusing to start: set a non-default database password in DATABASE_URL." >&2
            exit 1
            ;;
    esac

    php bin/console cache:warmup
fi

exec docker-php-entrypoint "$@"
