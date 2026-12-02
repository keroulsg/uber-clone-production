# Real-time architecture: what lives where

Rule: SQL holds what must be kept and audited (trips, payments, the double-entry journal, ratings, offers history). Fast, short-lived state belongs in Redis with a TTL. Money and trip state never leave SQL transactions.

| Data | Where it lives | Notes |
|---|---|---|
| Captain position | Redis when `LOCATION_STORE=redis` (GEO index `drivers:geo` plus a position key with a TTL of 120 s). Database column otherwise. | Redis mode: a ping touches only Redis. The SQL copy is written once a minute. Nearby search uses GEOSEARCH. A captain whose key expired is dropped from search. Fallback: `LOCATION_STORE=database` (default, used by the tests and the PC setup). |
| Online status | SQL flag `drivers.is_online` plus liveness from the position key | A captain who stops pinging disappears from dispatch after the TTL even if the flag is still true. |
| Pending offer per ride | SQL row in `ride_driver_offers` (the audit of who was offered), expiry by a delayed queue job (60 s). | Kept in SQL on purpose: it is also the history. Atomicity does not depend on it, see below. |
| Dispatch lock | Cache lock `dispatch:ride:{id}` (Redis in production) | Two workers cannot create two live offers for one ride. |
| Assignment | SQL transaction: ride row `FOR UPDATE`, captain row `FOR UPDATE`, re-check of his live rides | One ride gets one captain, one captain gets one live ride, even with racing accepts. Same code path for normal accept and bid selection. |
| Hex demand and supply | Computed per request from SQL. Now cached as one shared snapshot for `HEX_STATS_TTL` seconds (default 10, cache store = Redis in production). | Many riders opening the map cost one query, not one each. |
| Rate limits, idempotency, locks | Cache store (Redis in production) | |
| Broadcasts (position to rider, offers) | Reverb / broadcasting | Channel authorisation is tested. |

## What was moved or changed in this pass
- Per-ride dispatch lock, driver-row serialised assignment (new, tested).
- Hex stats snapshot cache (new, `HEX_STATS_TTL`, 0 disables).
- Teleport check uses a short cache entry per captain.

## What remains in SQL, and why
- Offers: needed as history for acceptance rate and disputes. If offer volume becomes a bottleneck, the next step is a Redis list of live offers with the SQL row written on resolve.
- Hex counters: still derived from SQL rows and the captains table. Moving them to Redis counters (INCR per cell with a 10 minute window) is the next step once the ride volume needs it. Not done because the shared snapshot already removes the per-request cost, and a second source of truth for demand would be hard to keep in step without load data.

## Testing Redis
The Redis tests (`RedisDriverLocationTest`) are skipped when no Redis is reachable. In CI add a Redis service (`redis:7`, port 6379) and set `LOCATION_STORE=redis` for that job. They run against a real Redis. They were skipped in the sandbox this work was done in (no Redis available), so the Redis paths are verified by the earlier live run only, not by this pass.

## Latency fix (measured)

Cause of the slow stages on a phone test:
1. Every broadcast event was queued (`ShouldBroadcast`) on the database queue, and the worker sleeps 3 seconds between polls when idle.
2. The driver location event sat on a queue named `broadcasts`, which the documented worker (`--queue=dispatch,default`) never reads. It was never delivered.
3. `BROADCAST_CONNECTION=log` in `.env.example`: no push at all unless the user edited it.
4. The first ride offer waited for a worker poll.

Fix: all ride-stage events are `ShouldBroadcastNow` and go through `App\Support\Realtime::emit()`, which sends after the database commit and never fails the request if the websocket server is down (logged instead). The first offer is dispatched after the booking response in the same process (`DISPATCH_AFTER_RESPONSE`, default on). Location pushes are throttled to one per second per driver (`LOCATION_BROADCAST_INTERVAL`).

Measured on one machine, local Reverb, SQLite, database queue, one rider and one driver, milliseconds from sending the request to the other side receiving the push:

| Stage | Before | After |
|---|---|---|
| Rider books, driver gets the offer | 1901 | 134 |
| Driver accepts, rider notified | 2714 | 42 |
| Driver location, rider map | never delivered | 47 |
| Driver arrived, rider notified | 1776 | 50 |
| Trip started, rider notified | 3062 | 57 |
| Trip completed, rider notified | 3033 | 74 |

Single runs, not averaged, loopback network. On a phone over Wi-Fi or mobile data add the network round trip. Not measured: the Flutter apps' own websocket handling, mobile networks, Redis queue, production Reverb behind TLS.

## Place search (destination autocomplete)

`GET /api/v1/places/search` and `GET /api/v1/places/reverse` (see docs/openapi.yaml). Data comes from a Photon server (OpenStreetMap), no key, configured in `config/places.php`. The public Photon server (photon.komoot.io) is fair-use: fine for development and early use, but for real traffic self-host Photon (or any Photon-compatible server) and set `PLACES_BASE_URL`. Results are cached (10 minutes for search, 1 day for reverse). Measured here: about 0.8 s for an uncached search, about 0.13 s cached, from a sandbox, so the apps should debounce typing (about 300 ms) and cancel stale requests. Coverage of Egyptian addresses and shop names in OpenStreetMap is uneven; the quality was not judged against Google Places.
