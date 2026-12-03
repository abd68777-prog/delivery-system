#!/usr/bin/env bash
set -e

cd /var/www/html

# Install dependencies if vendor is missing (e.g. a fresh bind mount without vendor/)
if [ ! -f vendor/autoload.php ]; then
    echo "[entrypoint] vendor/ missing -> composer install"
    composer install --no-interaction --prefer-dist
fi

# Create .env if it does not exist (the image never contains one)
if [ ! -f .env ]; then
    echo "[entrypoint] .env missing -> copying .env.example"
    cp .env.example .env
fi

# APP_KEY must be the same in every container (app, queue, reverb...).
# In production it has to come from the environment.
if [ -z "${APP_KEY}" ] && ! grep -qE '^APP_KEY=.+' .env; then
    if [ "${APP_ENV}" = "production" ]; then
        echo "[entrypoint] ERROR: APP_KEY is not set. Generate one with 'php artisan key:generate --show' and pass it as an environment variable." >&2
        exit 1
    fi
    echo "[entrypoint] generating APP_KEY (development only)"
    php artisan key:generate --force
fi

mkdir -p storage/framework/{cache,sessions,views} storage/logs bootstrap/cache
chown -R www-data:www-data storage bootstrap/cache 2>/dev/null || true

# Only the "app" container sets these, so they run once per start.
if [ "${RUN_MIGRATIONS:-false}" = "true" ]; then
    echo "[entrypoint] running migrations"
    php artisan migrate --force --no-interaction
fi

# Seeders are idempotent (e.g. the first manager from FIRST_MANAGER_EMAIL).
if [ "${RUN_SEEDERS:-false}" = "true" ]; then
    echo "[entrypoint] running seeders"
    php artisan db:seed --force --no-interaction
fi

# Config, routes, events and views cached once at start: no .env or config
# file is read per request. For code baked into the image only (docker-compose
# sets APP_OPTIMIZE), never for the bind-mounted "dev" service.
if [ "${APP_ENV}" = "production" ] || [ "${APP_OPTIMIZE:-false}" = "true" ]; then
    php artisan optimize --no-interaction
fi

exec "$@"
