#!/bin/sh
# nginx in production: start even before the first certificate exists, and
# pick up the renewed one. Runs with sh (no exec bit needed on the mount).
set -e

: "${DOMAIN:?DOMAIN is not set in .env}"
live="/etc/letsencrypt/live/${DOMAIN}"

# No certificate yet (first start): a temporary self-signed one, so nginx can
# listen on 443 and answer the Let's Encrypt challenge on 80. deploy.sh then
# replaces it with the real one (certbot certonly) and reloads nginx.
if [ ! -f "${live}/fullchain.pem" ]; then
    echo "[nginx] no certificate for ${DOMAIN}: a temporary self-signed one"
    apk add --no-cache openssl >/dev/null
    mkdir -p "${live}"
    openssl req -x509 -nodes -newkey rsa:2048 -days 2 \
        -keyout "${live}/privkey.pem" -out "${live}/fullchain.pem" \
        -subj "/CN=${DOMAIN}" >/dev/null 2>&1
fi

# certbot renews in its own container; reload every 6 hours to use it.
(while :; do sleep 6h; nginx -s reload; done) &

exec /docker-entrypoint.sh nginx -g 'daemon off;'
