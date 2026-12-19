#!/usr/bin/env bash
# Bring the Go backend up inside a GitHub Codespace: dependencies, a SQLite
# database with the demo accounts, and the API on port 8000 (public).
# Runs on every codespace start; the database is only created once.
set -euo pipefail

cd "$(dirname "$0")/.."
ROOT="$PWD"

echo "[go] composer install"
if [ ! -d vendor ]; then
  composer install --no-dev --prefer-dist --no-scripts --no-interaction
fi

echo "[go] .env"
if [ ! -f .env ]; then
  cat > .env <<'ENV'
APP_NAME=Go
APP_ENV=production
APP_KEY=base64:SElTC/vqAsJWbwWYZPdBpy+heZSkGPXztB96HLh5V7U=
APP_DEBUG=false
APP_URL=http://localhost:8000
APP_LOCALE=en
APP_FALLBACK_LOCALE=en
LOG_CHANNEL=stderr
LOG_LEVEL=warning

DB_CONNECTION=sqlite
DB_DATABASE=database/database.sqlite

SESSION_DRIVER=database
SESSION_SECURE_COOKIE=false
CACHE_STORE=database
QUEUE_CONNECTION=database
FILESYSTEM_DISK=local
TRUSTED_PROXIES=*

CORS_ALLOWED_ORIGINS=*
SANCTUM_STATEFUL_DOMAINS=localhost
SANCTUM_EXPIRATION=43200
BROADCAST_CONNECTION=log
REVERB_ENABLED=false

MAIL_MAILER=log
OTP_DRIVER=
PUSH_DRIVER=log

ROUTING_DRIVER=osrm
OSRM_BASE_URL=https://router.project-osrm.org
PLACES_BASE_URL=https://photon.komoot.io
INTERCITY_PRICING=formula

PAYMENTS_WALLET_ENABLED=false
LOYALTY_PROGRAMS_ENABLED=false
SERVICE_AREA_ENFORCE_WHEN_EMPTY=true
LOCATION_STORE=database

SEED_DEMO=true
ALLOW_DEMO_SEED=true
RUN_WORKERS=false
ENV
fi

mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views \
         storage/logs storage/app/public bootstrap/cache
chmod -R u+rwX storage bootstrap/cache

echo "[go] database"
if [ ! -s database/database.sqlite ]; then
  touch database/database.sqlite
  php artisan migrate --force --no-interaction
  php artisan db:seed --class=DemoSeeder --force --no-interaction
fi

# The admin page is a React build that is not in the repo. A placeholder keeps
# "/" from erroring; the API under /api/v1 does not need it.
if [ ! -f resources/react-app/dist/index.html ]; then
  mkdir -p resources/react-app/dist
  printf '<!doctype html><meta charset="utf-8"><title>Go API</title><p>Go API is running. Health: <a href="/up">/up</a> &middot; API: /api/v1</p>\n' \
    > resources/react-app/dist/index.html
fi

php artisan storage:link >/dev/null 2>&1 || true
php artisan config:clear >/dev/null 2>&1 || true

if ! pgrep -f "artisan serve" >/dev/null 2>&1; then
  echo "[go] serving on 0.0.0.0:8000"
  nohup php artisan serve --host=0.0.0.0 --port=8000 > /tmp/go-serve.log 2>&1 &
  sleep 3
fi

curl -s -o /dev/null -w "[go] GET /up -> %{http_code}\n" http://127.0.0.1:8000/up || true
