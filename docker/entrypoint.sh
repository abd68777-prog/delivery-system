#!/usr/bin/env bash
set -e

cd /var/www/html

# Install dependencies if vendor is missing (e.g. fresh bind mount)
if [ ! -f vendor/autoload.php ]; then
    echo "[entrypoint] vendor/ missing -> composer install"
    composer install --no-interaction --prefer-dist
fi

# Create .env if it does not exist
if [ ! -f .env ]; then
    echo "[entrypoint] .env missing -> copying .env.example"
    cp .env.example .env
fi

# Generate APP_KEY if not set (neither in env nor in .env)
if [ -z "${APP_KEY}" ] && ! grep -qE '^APP_KEY=.+' .env; then
    echo "[entrypoint] generating APP_KEY"
    php artisan key:generate --force
fi

mkdir -p storage/framework/{cache,sessions,views} storage/logs bootstrap/cache
chown -R www-data:www-data storage bootstrap/cache 2>/dev/null || true

if [ "${RUN_MIGRATIONS:-false}" = "true" ]; then
    echo "[entrypoint] running migrations"
    php artisan migrate --force
fi

if [ "${APP_ENV}" = "production" ]; then
    php artisan config:cache
    php artisan route:cache
    php artisan view:cache
    php artisan event:cache
fi

exec "$@"
