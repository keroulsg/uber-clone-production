<?php

namespace App\Services\Loyalty;

use App\Enums\RideStatus;
use App\Models\Driver;
use App\Models\DriverDebt;
use App\Models\LoyaltyPoint;
use App\Models\Ride;
use App\Services\DriverDebtService;
use App\Services\LedgerPostingService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Points, tiers and the platform-funded benefits that come with them. Money stays in the journal and in commission debt, never a wallet. */
class LoyaltyService
{
    // ---- Rider ----

    public function riderEarnedPoints(int $userId): int
    {
        $months = (int) LoyaltyConfig::get()['rider']['expiry_months'];

        return (int) LoyaltyPoint::where('user_id', $userId)->where('role', 'rider')->where('kind', 'earn')
            ->where('created_at', '>=', now()->subMonths($months))->sum('points');
    }

    public function riderBalance(int $userId): int
    {
        return (int) LoyaltyPoint::where('user_id', $userId)->where('role', 'rider')->sum('points');
    }

    /** @return array{tier: array, next: ?array, points: int, balance: int, to_next: ?int, progress: float} */
    public function riderStatus(int $userId): array
    {
        $tiers = collect(LoyaltyConfig::get()['rider']['tiers'])->sortBy('min_points')->values();
        $points = $this->riderEarnedPoints($userId);
        $tier = $tiers->last(fn ($t) => $points >= $t['min_points']) ?? $tiers->first();
        $next = $tiers->first(fn ($t) => $t['min_points'] > $points);
        $floor = (int) $tier['min_points'];

        return [
            'tier' => $tier, 'next' => $next, 'points' => $points, 'balance' => $this->riderBalance($userId),
            'to_next' => $next ? $next['min_points'] - $points : null,
            'progress' => $next ? round(($points - $floor) / max(1, $next['min_points'] - $floor), 3) : 1.0,
        ];
    }

    /** Freezes the rider's current discount on the ride when it is booked, so the price shown never changes mid-trip. */
    public function snapshotDiscount(Ride $ride): void
    {
        if (! LoyaltyConfig::programsEnabled() || ! $ride->rider_id || $ride->payment_method === 'wallet') {
            return;
        }
        $tier = $this->riderStatus((int) $ride->rider_id)['tier'];
        if (($tier['discount_pct'] ?? 0) > 0) {
            $ride->loyalty_discount_pct = $tier['discount_pct'];
            $ride->loyalty_discount_cap = $tier['discount_cap'];
        }
    }

    public static function discountFor(Ride $ride): float
    {
        $pct = (float) $ride->loyalty_discount_pct;
        $fare = (float) ($ride->actual_fare ?? $ride->agreed_fare ?? 0);
        if ($pct <= 0 || $fare <= 0 || $ride->payment_method === 'wallet') {
            return 0.0;
        }

        return round(min((float) $ride->loyalty_discount_cap, $fare * $pct / 100), 2);
    }

    // ---- Captain ----

    /** @return array{tier: array, rank: int, next: ?array, trips: int, rating: float, acceptance: float, progress: float} */
    public function captainStatus(Driver $driver): array
    {
        $cfg = LoyaltyConfig::get()['captain'];
        $tiers = collect($cfg['tiers'])->sortBy('min_trips')->values();
        $trips = Ride::where('driver_id', $driver->id)->whereIn('status', [RideStatus::RideCompleted, RideStatus::Completed])
            ->where('completed_at', '>=', now()->subDays((int) $cfg['window_days']))->count();
        $rating = (float) $driver->average_rating;
        $acc = (float) $driver->acceptance_rate;

        $rank = 0;
        foreach ($tiers as $i => $t) {
            if ($trips >= $t['min_trips'] && $rating >= $t['min_rating'] && $acc >= $t['min_acceptance']) {
                $rank = $i;
            }
        }
        $next = $tiers[$rank + 1] ?? null;

        return [
            'tier' => $tiers[$rank], 'rank' => $rank, 'next' => $next, 'trips' => $trips, 'rating' => $rating, 'acceptance' => $acc,
            'progress' => $next ? round(min(1, $trips / max(1, $next['min_trips'])), 3) : 1.0,
        ];
    }

    // ---- Ranks (concept boards 03 and 04) ----
    //
    // A rank is lifetime and identity-only; the point tier above keeps owning the
    // discounts and the commission cut. See RankService for the ladder itself.

    /** @return array<string, mixed> */
    public function riderRank(int $userId): array
    {
        return app(RankService::class)->riderRank($userId);
    }

    /** @return array<string, mixed> */
    public function captainRank(Driver $driver): array
    {
        return app(RankService::class)->captainRank($driver);
    }

    /** Stores the rank code on the account so reports and the admin panel can read it without recomputing. */
    public function refreshRanks(?Ride $ride, ?Driver $driver): void
    {
        $ranks = app(RankService::class);
        if ($ride?->rider_id) {
            $rank = $ranks->riderRank((int) $ride->rider_id);
            // A rank that has not been earned is stored as null, never as the
            // bottom rung: the column means "the rank this account holds".
            DB::table('users')->where('id', $ride->rider_id)->update([
                'rank_code' => $rank['reached'] ? $rank['code'] : null, 'rank_updated_at' => now(),
            ]);
        }
        if ($driver) {
            $rank = $ranks->captainRank($driver);
            DB::table('drivers')->where('id', $driver->id)->update([
                'rank_code' => $rank['reached'] ? $rank['code'] : null, 'rank_updated_at' => now(),
            ]);
        }
    }

    public function refreshCaptainTier(Driver $driver): int
    {
        $rank = $this->captainStatus($driver)['rank'];
        if ((int) $driver->loyalty_tier !== $rank) {
            Driver::where('id', $driver->id)->update(['loyalty_tier' => $rank]);
        }

        return $rank;
    }

    /** Percentage points taken off the commission rate for this captain. Zero while programs are off. */
    public function commissionReductionPct(?Driver $driver): float
    {
        if (! $driver || ! LoyaltyConfig::programsEnabled()) {
            return 0.0;
        }

        return (float) ($this->captainStatus($driver)['tier']['commission_reduction_pct'] ?? 0);
    }

    // ---- Completion hook ----

    /** Called once a trip is completed and paid. Never throws: loyalty must not break a finished trip. */
    public function onRideCompleted(Ride $ride): void
    {
        try {
            $ride = Ride::find($ride->id);
            if (! $ride || ! TripQualifier::qualifies($ride)) {
                return;
            }
            $cfg = LoyaltyConfig::get();
            $driver = Driver::find($ride->driver_id);

            $fare = (float) ($ride->actual_fare ?? $ride->agreed_fare ?? 0);
            $this->earn((int) $ride->rider_id, 'rider', max(1, (int) floor($fare / 10 * $cfg['rider']['points_per_10_egp'])), "ride-{$ride->id}-rider", $ride->id, 'Completed trip', now()->addMonths((int) $cfg['rider']['expiry_months']));
            if ($driver?->user_id) {
                $this->earn((int) $driver->user_id, 'captain', (int) $cfg['captain']['points_per_trip'], "ride-{$ride->id}-captain", $ride->id, 'Completed trip', now()->addMonths(12));
            }
            if ($driver) {
                $this->refreshCaptainTier($driver);
            }

            if (LoyaltyConfig::programsEnabled() && $driver) {
                $this->creditRiderDiscount($ride, $driver);
                app(BonusService::class)->evaluate($driver);
            }

            // Ranks last, and on their own: a rank is identity, so a problem
            // storing it may never cost the trip its points, its discount or its
            // bonus. Missing rank columns are the case this guards.
            try {
                $this->refreshRanks($ride, $driver);
            } catch (\Throwable $e) {
                Log::warning('Rank refresh failed', ['ride_id' => $ride->id, 'error' => $e->getMessage()]);
            }
        } catch (\Throwable $e) {
            Log::error('Loyalty hook failed', ['ride_id' => $ride->id, 'error' => $e->getMessage()]);
        }
    }

    public function earn(int $userId, string $role, int $points, string $key, ?int $rideId, string $note, $expiresAt = null): void
    {
        if ($points <= 0) {
            return;
        }
        try {
            DB::transaction(fn () => LoyaltyPoint::create(['user_id' => $userId, 'role' => $role, 'points' => $points, 'kind' => 'earn', 'note' => $note, 'ride_id' => $rideId, 'idempotency_key' => $key, 'expires_at' => $expiresAt]));
        } catch (UniqueConstraintViolationException) {
            // already awarded for this trip
        }
    }

    /** The captain collected less cash because of the rider's discount, so the platform credits him against his commission debt. */
    private function creditRiderDiscount(Ride $ride, Driver $driver): void
    {
        $discount = self::discountFor($ride);
        if ($discount <= 0 || $ride->loyalty_discount !== null) {
            return;
        }
        DB::transaction(function () use ($ride, $driver, $discount) {
            Ride::where('id', $ride->id)->update(['loyalty_discount' => $discount]);
            DriverDebt::create(['driver_id' => $driver->id, 'ride_id' => $ride->id, 'type' => 'loyalty_discount_credit', 'amount' => -$discount]);
            $f = number_format($discount, 2, '.', '');
            app(LedgerPostingService::class)->post("loyalty-discount-{$ride->id}", "Rider loyalty discount on ride #{$ride->id}", [
                ['account' => 'loyalty_discount_expense', 'type' => 'expense', 'debit' => $f],
                ['account' => "cash_held_by_driver:{$driver->user_id}", 'type' => 'asset', 'credit' => $f, 'user_id' => $driver->user_id],
            ], 'ride', $ride->id);
        });
        app(DriverDebtService::class)->refreshDriverState($driver);
    }

    /** Points past their expiry are written off with a matching negative row. Idempotent. */
    public function expirePoints(): int
    {
        $n = 0;
        LoyaltyPoint::where('kind', 'earn')->whereNotNull('expires_at')->where('expires_at', '<', now())->orderBy('id')->each(function ($row) use (&$n) {
            try {
                DB::transaction(fn () => LoyaltyPoint::create(['user_id' => $row->user_id, 'role' => $row->role, 'points' => -$row->points, 'kind' => 'expire', 'note' => 'Points expired', 'ride_id' => $row->ride_id, 'idempotency_key' => "expire-{$row->id}"]));
                $n++;
            } catch (UniqueConstraintViolationException) {
            }
        });

        return $n;
    }
}
