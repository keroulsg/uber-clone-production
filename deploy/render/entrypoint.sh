#!/bin/sh
# Render Free entrypoint. Free web services have no shell and no one-off jobs, so everything that
# would normally be a manual step (migrations, demo data) has to happen here, at boot.
set -e

PORT="${PORT:-10000}"
sed -i "s/^Listen 80$/Listen ${PORT}/" /etc/apache2/ports.conf
sed -i "s/:10000>/:${PORT}>/" /etc/apache2/sites-available/000-default.conf

php artisan config:clear >/dev/null 2>&1 || true
php artisan storage:link >/dev/null 2>&1 || true

echo "[entrypoint] migrations"
php artisan migrate --force --no-interaction || echo "[entrypoint] WARNING: migrate failed, starting anyway"

# Set DEMO_SEED=1 for the first boot only, then remove it. The seeder is first-or-new per account,
# so a repeat run does not duplicate people, but it is pointless on every cold start.
if [ "${DEMO_SEED:-0}" = "1" ]; then
    echo "[entrypoint] demo data"
    php artisan db:seed --class=DemoSeeder --force --no-interaction || echo "[entrypoint] WARNING: demo seed failed"
fi

exec apache2-foreground
