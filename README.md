# Ride-hailing backend (Cairo and Giza)

Laravel 13 / PHP 8.4 API for a rider app, a captain app and an admin web panel. Payment is **cash or the captain's InstaPay number only**: the rider pays the captain directly and the captain ends the trip. There is no payment gateway and no wallet top-up. The platform's commission is tracked as captain debt and a double-entry journal.

## Quick start (SQLite, no Redis, no server)
```
composer install
cp .env.example .env && php artisan key:generate
touch database/database.sqlite && php artisan migrate --seed --seeder=DemoSeeder
php artisan serve                       # API on :8000
php artisan queue:work --queue=dispatch,default   # offers to captains
php artisan schedule:work               # scheduled rides, expiry reminders, bonuses
```
Demo logins (local only, password `password123`): `admin@test.com`, `rider@test.com`, `driver@test.com`. Phone setup on your own PC: [docs/LOCAL_RUN.md](docs/LOCAL_RUN.md).

## Tests and checks
```
php artisan test                         # 300+ tests, SQLite in memory
DB_CONNECTION=pgsql DB_DATABASE=... php artisan test   # same suite on Postgres
vendor/bin/pint --test                   # formatting
vendor/bin/phpstan analyse               # Larastan level 5, existing findings in phpstan-baseline.neon
composer audit                           # dependency advisories
php artisan security:check               # production hardening list
```
Four Redis tests skip unless a Redis server is reachable (CI: add a `redis:7` service).

## Production switches (.env)
`LOCATION_STORE=redis` (live positions in Redis), `CACHE_STORE=redis`, `QUEUE_CONNECTION=redis`, `TRUSTED_PROXIES`, `CORS_ALLOWED_ORIGINS`, `OTP_DRIVER`/Twilio keys, `PAYMENTS_WALLET_ENABLED=false`, `LOYALTY_PROGRAMS_ENABLED=false` (turn on when you decide to fund bonuses and discounts). Scheduler: `* * * * * php artisan schedule:run`.

## Layout
`app/Http/Controllers/Api` (HTTP only), `app/Services` (business rules: dispatch, payments, ledger, loyalty), `app/Repositories`, `app/Policies`, `app/Models`, `routes/api.php`, `resources/react-app` (admin web, `npm run build`).

## Docs
[docs/SECURITY.md](docs/SECURITY.md) (what is protected and the server checklist) · [docs/REALTIME.md](docs/REALTIME.md) (Redis versus SQL) · [docs/LOYALTY_AND_BONUSES.md](docs/LOYALTY_AND_BONUSES.md) · [docs/PRODUCT_STATUS.md](docs/PRODUCT_STATUS.md) (what is built and verified) · [docs/openapi.yaml](docs/openapi.yaml) · [docs/load-test.md](docs/load-test.md)

## Rules of this repo
Work happens on `phase2`; do not push to `master`. Migrations are additive. Never run `migrate:fresh` on real data.
