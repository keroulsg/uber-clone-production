<?php

namespace App\Services\Loyalty;

use App\Enums\RideStatus;
use App\Models\Driver;
use App\Models\Referral;
use App\Models\Ride;

/**
 * The six KHEDIVE ranks per side, with the thresholds the owner set.
 *
 * A rank is identity, not money: it is decided by completed trips over the whole
 * life of the account, so it never drops, and it carries no discount. Points and
 * the four point tiers keep doing the money side of loyalty exactly as before.
 *
 * Only what the database can prove is enforced: completed trips. The rating and
 * referral gates the boards printed are off in the ladder, so the app shows the
 * same one condition the server checks. The rest of what the boards print
 * (complaints, the safety course, the quality sign-off) is shown to the person as
 * text and checked by hand in the admin panel.
 */
class RankService
{
    /** @return array{code: string, name: string, name_ar: string, min_trips: int, trips: int, next: ?array, remaining_trips: int, progress: float, rank: int, reached: bool} */
    public function riderRank(int $userId): array
    {
        $ranks = LoyaltyConfig::get()['rider']['ranks'] ?? [];

        return $this->build($ranks, $this->riderTrips($userId), [
            'min_referrals' => $this->qualifiedReferrals($userId),
        ]);
    }

    /** @return array{code: string, name: string, name_ar: string, min_trips: int, trips: int, next: ?array, remaining_trips: int, progress: float, rank: int, reached: bool} */
    public function captainRank(Driver $driver): array
    {
        $ranks = LoyaltyConfig::get()['captain']['ranks'] ?? [];

        return $this->build($ranks, $this->captainTrips($driver), [
            'min_rating' => (float) $driver->average_rating,
        ]);
    }

    /** Completed trips, ever. Not a window: the board's ladder is a lifetime one. */
    public function riderTrips(int $userId): int
    {
        return Ride::where('rider_id', $userId)
            ->whereIn('status', [RideStatus::RideCompleted, RideStatus::Completed])
            ->count();
    }

    public function captainTrips(Driver $driver): int
    {
        return Ride::where('driver_id', $driver->id)
            ->whereIn('status', [RideStatus::RideCompleted, RideStatus::Completed])
            ->count();
    }

    /** A referral counts once the referred friend has actually ridden (qualified or rewarded). */
    public function qualifiedReferrals(int $userId): int
    {
        return Referral::where('referrer_id', $userId)->whereIn('status', ['qualified', 'rewarded'])->count();
    }

    /**
     * Walks the ladder and returns the highest rung the person has reached.
     * [measured] carries the values the conditions are checked against; a
     * condition the ladder names but the caller did not measure is ignored, so a
     * missing counter can never hold someone back by accident.
     */
    private function build(array $ranks, int $trips, array $measured): array
    {
        $ranks = collect($ranks)->sortBy('min_trips')->values();
        $reached = null;
        $reachedIndex = -1;

        foreach ($ranks as $i => $rank) {
            if ($trips < (int) ($rank['min_trips'] ?? 0)) {
                continue;
            }
            if (! $this->conditionsMet($rank, $measured)) {
                continue;
            }
            $reached = $rank;
            $reachedIndex = $i;
        }

        // Nobody starts at a rank they have not earned: with no completed trip the
        // answer is the bottom of the ladder, marked as not yet reached.
        if ($reached === null) {
            $first = $ranks->first() ?? ['code' => '', 'name' => '', 'name_ar' => '', 'min_trips' => 0];

            return [
                'code' => (string) ($first['code'] ?? ''),
                'name' => (string) ($first['name'] ?? ''),
                'name_ar' => (string) ($first['name_ar'] ?? ''),
                'min_trips' => (int) ($first['min_trips'] ?? 0),
                'trips' => $trips,
                'next' => $this->nextOf($ranks, -1),
                'remaining_trips' => max(0, (int) ($first['min_trips'] ?? 0) - $trips),
                'progress' => 0.0,
                'rank' => 0,
                'reached' => false,
            ];
        }

        $next = $this->nextOf($ranks, $reachedIndex);
        $floor = (int) ($reached['min_trips'] ?? 0);
        $ceiling = $next['min_trips'] ?? null;

        return [
            'code' => (string) $reached['code'],
            'name' => (string) $reached['name'],
            'name_ar' => (string) ($reached['name_ar'] ?? ''),
            'min_trips' => $floor,
            'trips' => $trips,
            'next' => $next,
            'remaining_trips' => $ceiling === null ? 0 : max(0, (int) $ceiling - $trips),
            'progress' => $ceiling === null ? 1.0 : round(min(1, max(0, ($trips - $floor) / max(1, (int) $ceiling - $floor))), 3),
            'rank' => $reachedIndex,
            'reached' => true,
        ];
    }

    private function nextOf($ranks, int $reachedIndex): ?array
    {
        $next = $ranks[$reachedIndex + 1] ?? null;
        if (! $next) {
            return null;
        }

        return [
            'code' => (string) $next['code'],
            'name' => (string) ($next['name'] ?? ''),
            'name_ar' => (string) ($next['name_ar'] ?? ''),
            'min_trips' => (int) ($next['min_trips'] ?? 0),
        ];
    }

    private function conditionsMet(array $rank, array $measured): bool
    {
        foreach ($measured as $key => $value) {
            if (! array_key_exists($key, $rank)) {
                continue;
            }
            if ($value < (float) $rank[$key]) {
                return false;
            }
        }

        return true;
    }
}
