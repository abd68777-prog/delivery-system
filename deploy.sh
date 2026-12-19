#!/usr/bin/env bash
# Deploys (or updates) the production stack on the VPS. docs/DEPLOY.md.
#   ./deploy.sh            pull, build, start, migrate, check
#   ./deploy.sh --no-pull  the same on the code already here
set -euo pipefail

cd "$(dirname "$0")"

compose() { docker compose -f docker-compose.prod.yml ${profiles[@]+"${profiles[@]}"} "$@"; }

[ -f .env ] || { echo "No .env: copy .env.production.example to .env and fill it (docs/DEPLOY.md)." >&2; exit 1; }

env_value() { grep -E "^$1=" .env | tail -n1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//'; }
DOMAIN="$(env_value DOMAIN)"
EMAIL="$(env_value LETSENCRYPT_EMAIL)"
FRONTEND_PATH="$(env_value FRONTEND_PATH)"
FRONTEND_PATH="${FRONTEND_PATH:-../delivery-frontend}"
HTTPS_PORT="$(env_value HTTPS_PORT)"
HTTPS_PORT="${HTTPS_PORT:-443}"

for key in DOMAIN APP_KEY DB_PASSWORD DB_ROOT_PASSWORD CLERK_ISSUER CLERK_JWT_KEY REVERB_APP_KEY REVERB_APP_SECRET; do
    [ -n "$(env_value "$key")" ] || { echo "Set $key in .env first." >&2; exit 1; }
done

# The frontend is built and started when its repository is next to this one.
profiles=()
if [ -d "$FRONTEND_PATH" ]; then
    profiles=(--profile frontend)
else
    echo "Note: no frontend at $FRONTEND_PATH, only the API is deployed (/ answers 502)."
fi

if [ "${1:-}" != "--no-pull" ]; then
    echo "== git pull"
    git pull --ff-only
fi

echo "== build"
# Sentry ties each error to the deployed commit (docker-compose.prod.yml).
SENTRY_RELEASE="$(git rev-parse --short HEAD 2>/dev/null || true)"
export SENTRY_RELEASE
compose build --pull

echo "== start (the app container migrates and caches the config at start)"
compose up -d --remove-orphans

# First deploy: nginx runs on a temporary self-signed certificate; ask Let's
# Encrypt for the real one through the HTTP challenge, then reload nginx.
# (DOMAIN=localhost is a trial run on a PC: it keeps the self-signed one.)
curl_tls=()
if [ "$DOMAIN" = "localhost" ]; then
    curl_tls=(--insecure)
elif ! compose run --rm --entrypoint sh certbot -c "test -f /etc/letsencrypt/renewal/${DOMAIN}.conf"; then
    [ -n "$EMAIL" ] || { echo "Set LETSENCRYPT_EMAIL in .env for the first certificate." >&2; exit 1; }
    echo "== first certificate for ${DOMAIN}"
    compose run --rm --entrypoint sh certbot -c "rm -rf /etc/letsencrypt/live/${DOMAIN} /etc/letsencrypt/archive/${DOMAIN}"
    compose run --rm --entrypoint certbot certbot certonly --webroot -w /var/www/certbot \
        -d "${DOMAIN}" --email "${EMAIL}" --agree-tos --no-eff-email --non-interactive
    compose exec nginx nginx -s reload
fi

# Up to two minutes: on a first deploy the health check waits for the first
# queue heartbeat, which the scheduler sends at the start of a minute.
echo "== waiting for the API"
url="https://${DOMAIN}:${HTTPS_PORT}/api/v1/health"
for _ in $(seq 1 60); do
    if curl -fsS ${curl_tls[@]+"${curl_tls[@]}"} --max-time 5 "$url" >/dev/null 2>&1; then
        echo "OK: $url"
        compose ps
        exit 0
    fi
    sleep 2
done

echo "The API does not answer on $url. Logs: docker compose -f docker-compose.prod.yml logs --tail=100 app nginx" >&2
exit 1
