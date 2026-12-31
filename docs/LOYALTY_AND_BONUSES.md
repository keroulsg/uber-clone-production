# Loyalty and trip bonuses

Everything below is configurable by an admin (React admin, "Bonuses and loyalty", or the API). The defaults here are my picks. **Programs ship OFF** (`LOYALTY_PROGRAMS_ENABLED=false`, or the switch on the admin page): they cost the platform money, so the owner turns them on. While off, points, tiers and progress still show, but no bonus is paid, no rider discount is given and no commission is cut.

## Qualifying trip (used by points and bonuses)
A trip counts only if it is completed, the captain is not the rider, it is at least 1 km and 3 minutes, and the same rider and captain have not already done 2 trips that day. Cancelled trips never count.

## Captain trip bonuses
Rules are rows an admin edits: period (daily, or weekly Saturday to Friday, Cairo time), trips needed, reward in EGP, optional peak window (only trips picked up inside it count), optional streak of N days in a row, minimum rating, minimum acceptance rate, start and end dates, active flag.

Seeded rules (all inactive until switched on): daily 8 trips = 40 EGP, daily 12 = 80, weekly 40 = 250, weekly 70 = 500, evening peak 17:00-21:00 5 trips = 30, 5-day streak = 60. Rating at least 4.5 and acceptance at least 70% (weekly 70 trips: 4.6 and 75%).

Payout: no wallet, no gateway. The reward is a negative `driver_debts` row (type `bonus_credit`), so it reduces what the captain owes in commission; credit beyond his debt carries forward against future commission. A balanced journal entry is posted (debit `bonus_expense`, credit `cash_held_by_driver:{user}`). `driver_bonus_awards` has a unique key (rule, captain, period), so a period can never pay twice, and rows are immutable. Awards are written to the audit log and the captain gets a notification. Awarding runs when a trip completes and every 10 minutes (`bonuses:award`).

## Points and tiers
- Rider: 1 point per full 10 EGP of fare (at least 1) per qualifying trip. Points expire after 12 months (`loyalty:expire` logic inside `bonuses:award`, written as negative rows). Tier uses points earned in the last 12 months: Bronze 0, Silver 200, Gold 600, Platinum 1500.
  - Benefits when programs are on: Silver priority support; Gold 5% off, capped at 15 EGP per trip; Platinum 10% off, capped at 30 EGP.
  - The discount is frozen on the ride at booking. The rider pays the captain `fare - discount` by cash or InstaPay (the amount shown in the app already has it taken off). The platform funds it: the captain is credited the same amount against his commission debt (type `loyalty_discount_credit`) and the journal records debit `loyalty_discount_expense`. Wallet rides get no discount.
- Captain: 10 points per qualifying trip. Tier from the last 90 days: Silver 60 trips and rating 4.6; Gold 150, 4.7 and acceptance 80%; Platinum 300, 4.8 and acceptance 85%.
  - Benefits when programs are on: commission cut of 1, 2, 3 percentage points by tier (admin cannot set more than 5), and within the same 300 m band of the pickup a higher tier is offered the trip first.
- The points ledger (`loyalty_points`) is append-only with a unique key per trip, so repeated completion events cannot double-award.

## API
Rider and captain: `GET /loyalty/me`, `GET /loyalty/history`, `GET /driver/loyalty`, `GET /driver/bonuses/progress` (rules with current, target, percent, next), `GET /driver/bonuses/history`. Ride payload gets `loyalty {discount, discountPct}` when a discount applies.
Admin: `GET/PUT /admin/loyalty/config`, `GET/POST/PUT/DELETE /admin/bonus-rules`, `GET /admin/bonus-awards`. A rule that already paid is deactivated instead of deleted.


## Ranks (concept boards 03 and 04)

Two ladders live side by side and never touch each other's numbers:

| | decides | source |
|---|---|---|
| **Tier** (4 per side) | money: the rider's discount, the captain's commission cut | rider: points in the last 12 months; captain: trips in the last 90 days + rating + acceptance |
| **Rank** (5 per side) | identity only: the badge, the name, the avatar | completed trips, for the life of the account |

- Ranks never drop. `RankService` counts every completed trip the account ever
  had, so a quiet month cannot take a rank away.
- The six ranks are the owner's ladder, identical in the app and on the server:
  rider `mosafer` 0, `andy` 5, `bek` 20, `pasha` 50, `saheb_seraya` 120,
  `khedive` 250; captain `arabgy` 0, `hantourgy` 1000, `moallem_tafa` 2000,
  `sheikh_hanatra` 4000, `diwan` 7000, `khedive` 10000.
- Trips are the only gate. The referral and rating conditions the concept boards
  printed are off in `config/loyalty.php`, because the app shows the trip count
  alone and a hidden gate would hold someone back with nothing on screen to
  explain it. Complaints, the safety course and the quality sign-off are still
  printed to the captain as text and checked by hand in the admin panel.
- The answer is stored on `users.rank_code` / `drivers.rank_code` every time a
  trip completes, and recomputed on read, so the column can always be rebuilt
  from the `rides` table.
- `GET loyalty/me` and `GET driver/loyalty` return `rank` next to `tier`; both
  are additive, and the admin can edit the rank list under `loyalty_config` the
  same way as the tier list.
