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

## Update: booking latency (phase 2 work)
Cause: `POST /rides` ran the driver search inside the request (eligibility scan plus one active-ride query and one debt query per candidate driver), and built `booking_id` from `Ride::max('id')`. Fix: on a real queue the request only creates the ride and queues `DispatchRide` (after commit); eligibility is two set queries for the whole candidate list; booking id is random, unique.

`k6` is not available in every environment, so `loadtest/load.mjs` (Node 18+, no dependencies) runs the same scenario; `loadtest/run.sh` seeds, starts the PHP server and a queue worker and runs it. It counts a request as ok only if it returns JSON with a non-error status (an earlier run of mine passed against a broken server; that was a bug in the harness and is fixed).

Same box as before: 1 core, 6 PHP workers, queue worker, Postgres 16, Redis 6.2, and the load generator all sharing it. 100 drivers pinging, 30 riders, 30s:

| | before | after |
|---|---|---|
| book ride p50 / p95 | 1412 / 2712 ms (3 of 90 returned 500) | 821 / 1256 ms (93 of 93 returned 201) |
| driver ping p95 | 6459 ms | 2418 ms |
| every ride got an offer | yes (87/87) | yes (93/93) |

These are still saturated numbers, not capacity: every request is slow because one core is shared by everything. They show the booking path no longer does the search and no longer fails. Not measured: 4+ cores, php-fpm or Octane, separate DB and Redis hosts. The 31 s figure above came from a different run (k6, earlier code) and is not directly comparable.
