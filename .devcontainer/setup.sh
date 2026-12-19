#!/usr/bin/env bash
# Runs once when the codespace is created: dependencies, .env, SQLite database
# with the demo accounts, and the two Flutter web apps served from /rider and
# /driver (same origin as the API, so no CORS and no build-time URL).
# Safe to run again; the database and the apps are only built once.
set -euo pipefail

cd "$(dirname "$0")/.."

echo "[go] composer install"
if [ ! -d vendor ]; then
  composer install --no-dev --prefer-dist --no-scripts --no-interaction
fi

echo "[go] .env"
if [ ! -f .env ]; then
  cat > .env <<'ENV'
APP_NAME=Go
APP_ENV=production
APP_KEY=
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
  php artisan key:generate --force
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

# The two Flutter web apps are committed as zips under deploy/web and unpacked
# into public/, so the browser loads them from the same origin as the API.
unpack() {
  local zip="$1" dest="$2"
  if [ -f "$zip" ] && [ ! -f "$dest/index.html" ]; then
    mkdir -p "$dest"
    php -r '$z = new ZipArchive; if ($z->open($argv[1]) !== true) { exit(1); } $z->extractTo($argv[2]); $z->close();' "$zip" "$dest"
    echo "[go] unpacked $zip -> $dest"
  fi
}
unpack deploy/web/rider-web.zip public/rider
unpack deploy/web/driver-web.zip public/driver

# The admin page is a React build that is not in the repo. A small landing page
# keeps "/" useful: it links to both apps and to the health endpoint.
if [ ! -f resources/react-app/dist/index.html ]; then
  mkdir -p resources/react-app/dist
  cat > resources/react-app/dist/index.html <<'HTML'
<!doctype html>
<html lang="ar" dir="rtl"><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Go</title>
<style>
  body{font-family:system-ui,-apple-system,"Segoe UI",sans-serif;background:#FAF7F7;color:#241012;margin:0;
       display:flex;min-height:100vh;align-items:center;justify-content:center;padding:24px}
  .card{background:#fff;border-radius:18px;padding:28px;max-width:420px;width:100%;
        box-shadow:0 10px 30px rgba(138,20,36,.10)}
  h1{margin:0 0 6px;font-size:24px;color:#8A1424}
  p{margin:0 0 20px;color:#6b5b5d;font-size:15px;line-height:1.6}
  a.btn{display:block;text-align:center;text-decoration:none;background:#8A1424;color:#fff;
        padding:14px;border-radius:12px;font-size:17px;margin-bottom:12px}
  a.alt{background:#fff;color:#8A1424;border:1.5px solid #8A1424}
  code{background:#f4eeee;padding:2px 6px;border-radius:6px;font-size:13px}
  .foot{margin-top:18px;font-size:13px;color:#8b7b7d}
</style>
<div class="card">
  <h1>Go — تجربة</h1>
  <p>اختار التطبيق:</p>
  <a class="btn" href="/rider/">تطبيق الراكب</a>
  <a class="btn alt" href="/driver/">تطبيق الكابتن</a>
  <p class="foot">الدخول: <code>rider@test.com</code> أو <code>driver@test.com</code><br>الباسورد: <code>password123</code><br>
  الحالة: <a href="/up">/up</a> &middot; الـAPI: <code>/api/v1</code></p>
</div>
HTML
fi

php artisan storage:link >/dev/null 2>&1 || true
php artisan config:clear >/dev/null 2>&1 || true
echo "[go] setup done"
