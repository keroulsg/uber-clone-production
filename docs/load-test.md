# Load test (k6)

Script: `loadtest/k6.js`, seed: `loadtest/seed.php`, env template: `.env.load`.

## Setup (honest limits)
1 CPU core, ~2 GB RAM. k6, PHP built-in server (6 workers), one queue worker, Postgres 16 and Redis 6.2 all on the same box. Not production hardware. Numbers show relative behaviour and bugs, not capacity.

## Run (45s, 100 drivers sending locations, 30 riders booking)
- 295 requests, ~3.9 req/s, 0.33% failed (1 of 295)
- estimate-fare, driver ping, current-ride: all checks passed
- ride booking: median ~31s under saturation (CPU-bound on a single shared core), 29 of 30 succeeded (201 or 429)
- p95 request duration ~34s: threshold failed. Not acceptable; needs rerun on real hardware (2+ cores, separate DB/Redis, php-fpm/Octane).

## Bug found by the test
Caching Eloquent models in Redis failed under Laravel 13 (`serializable_classes=false`), giving 500s. Fixed in ServiceAreaService by caching plain arrays.

## Next
Profile booking (dispatch work inside the request), rerun on 4-core box with Octane/FPM and compare.
