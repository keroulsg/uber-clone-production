#!/bin/sh
# Container start-up for the Go backend.
# Everything here is idempotent: it runs on every boot and on every redeploy.
set -eu

PORT="${PORT:-8080}"
export PORT

echo "[go] starting on port ${PORT} (APP_ENV=${APP_ENV:-unset}, APP_URL=${APP_URL:-unset})"

# --- Apache listens on the port the host gives us ----------------------------
sed -ri "s/^Listen .*/Listen ${PORT}/" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf

if [ -z "${APP_KEY:-}" ]; then
    echo "[go] APP_KEY is empty. Generate one with: php artisan key:generate --show" >&2
    exit 1
fi

# --- Writable storage -------------------------------------------------------
if [ "$(id -u)" = "0" ]; then
    mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views \
             storage/logs storage/app/public bootstrap/cache
    chown -R www-data:www-data storage bootstrap/cache
fi

php artisan package:discover --ansi >/dev/null 2>&1 || true
php artisan storage:link >/dev/null 2>&1 || true

# config:cache is what makes production fast; it also proves the env is readable.
php artisan config:cache
# route:cache is skipped on purpose: routes/web.php serves the admin page through a closure,
# and Laravel cannot cache closure routes. view:cache is best effort.
php artisan view:cache >/dev/null 2>&1 || true

# --- Database: wait, then migrate (additive migrations only) ----------------
attempt=1
while ! php artisan migrate --force --no-interaction; do
    if [ "$attempt" -ge 10 ]; then
        echo "[go] migrate failed ${attempt} times. Check DB_HOST/DB_PORT/DB_DATABASE/DB_USERNAME/DB_PASSWORD/DB_SSLMODE." >&2
        exit 1
    fi
    echo "[go] database not reachable yet (attempt ${attempt}); retrying in 5s" >&2
    attempt=$((attempt + 1))
    sleep 5
done

# --- Demo data for a trial instance (accounts, areas, vehicle types) --------
if [ "${SEED_DEMO:-false}" = "true" ]; then
    echo "[go] seeding demo data (admin@test.com / rider@test.com / driver@test.com, password123)"
    php artisan db:seed --class=DemoSeeder --force --no-interaction || \
        echo "[go] demo seeding failed; continuing without it" >&2
fi

# --- Live push (Reverb), off unless asked for -------------------------------
if [ "${REVERB_ENABLED:-false}" = "true" ]; then
    echo "[go] Reverb websocket server on 127.0.0.1:6001"
    cat > /etc/supervisor/conf.d/reverb.conf <<'CONF'
[program:reverb]
command=/usr/local/bin/php /var/www/html/artisan reverb:start --host=127.0.0.1 --port=6001
directory=/var/www/html
user=www-data
autostart=true
autorestart=true
startsecs=5
stopasgroup=true
killasgroup=true
stdout_logfile=/dev/stdout
stdout_logfile_maxbytes=0
stderr_logfile=/dev/stderr
stderr_logfile_maxbytes=0
CONF
fi

# --- Workers: queue + scheduler ---------------------------------------------
# A memory-tight host can run the API alone: with RUN_WORKERS=false supervisor
# starts Apache only. Booked rides then wait at "searching" and scheduled rides
# are not released, because nothing is consuming the "dispatch" queue.
if [ "${RUN_WORKERS:-true}" != "true" ]; then
    echo "[go] RUN_WORKERS=${RUN_WORKERS}: queue worker and scheduler are off (API only)"
    for prog in queue scheduler; do
        sed -ri "/^\[program:${prog}\]/,/^$/{s/^autostart=true/autostart=false/}" \
            /etc/supervisor/conf.d/go.conf
    done
fi

# --- Run: Apache + queue worker + scheduler (+ Reverb) ----------------------
exec /usr/bin/supervisord -n -c /etc/supervisor/supervisord.conf
