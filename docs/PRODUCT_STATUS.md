# Product status (branch phase2)

Payments: cash and the captain's InstaPay number only. No payment gateway. The wallet is closed at launch.

## Built and covered by passing tests (SQLite and Postgres, 285 tests)
- Ride flow: estimate, book, offer, accept, arrive, start, complete, receipt, ratings both ways, captain earnings.
- Server-side fare: distance, time, class multiplier, peak, night, surge. Pricing snapshot stored on each ride.
- Price negotiation, scheduled rides, recurring rides (daily/weekly), SOS, trip sharing, referrals.
- Intercity: whole car (ride flow), shared seats and parcels (row-locked, never oversold), cash or InstaPay number.
- Tourism and VIP packages (hourly or fixed route), booked in advance, admin assigns a captain.
- Hex grid (own index, 1 km edge): demand/supply surge per hex, admin overrides, captain overlay, rider indicator, offer order by hex ring.
- Double-entry journal posted from ride payment, commission settlement and intercity completion. Entries balance, are idempotent and immutable.
- Captain document expiry reminders (30, 7, 1 days, expired). Rider cancellation fee recorded when no wallet.
- Token expiry (30 days), immutable per-user ledger, idempotency on booking, cancel, complete.

## Run by hand against the live server (php artisan serve + queue worker, DemoSeeder)
Login (3 roles), full ride, hex override changing the fare, intercity seat/parcel, tour booking and assignment, trial balance, and the admin web pages (screenshots taken against the live backend).

## Not verified
- Anything on a real phone or with the real Flutter apps.
- Redis paths (4 tests skipped without Redis), real maps routing provider, push notifications (no FCM sender).
- Load beyond the load-test notes in docs/load-test.md.

## Needs the owner's decision
- Promo codes at booking (who funds the discount).
- Commission rate for intercity seats and parcels (default 10, Setting `intercity_commission_rate`).
- Push notifications (needs the owner's Firebase credentials).
- Licensing, insurance, tax and data-protection requirements for Egypt: confirm with a local lawyer. Nothing here assumes compliance.

## Scheduler
Run `php artisan schedule:work` (or a cron calling `schedule:run` every minute). It releases scheduled rides, generates recurring rides and sends document reminders.

## Env switches
HEX_EDGE_KM, HEX_SURGE_ENABLED, HEX_DISPATCH_ENABLED, SANCTUM_EXPIRATION, CORS_ALLOWED_ORIGINS, PAYMENTS_WALLET_ENABLED.
