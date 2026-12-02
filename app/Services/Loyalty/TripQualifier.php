<?php

namespace App\Services\Loyalty;

use App\Enums\RideStatus;
use App\Models\Driver;
use App\Models\Ride;

/** Decides whether a finished trip counts for points and bonuses. Cancelled, tiny, self-booked or farmed trips do not. */
class TripQualifier
{
    public static function qualifies(Ride $ride): bool
    {
        if (! $ride->driver_id || ! in_array($ride->status, [RideStatus::RideCompleted, RideStatus::Completed], true)) {
            return false;
        }
        $abuse = LoyaltyConfig::get()['abuse'];

        $driverUser = Driver::where('id', $ride->driver_id)->value('user_id');
        if ($driverUser !== null && (int) $driverUser === (int) $ride->rider_id) {
            return false; // booked his own ride
        }

        $km = (float) ($ride->actual_distance ?? $ride->estimated_distance ?? 0);
        $minutes = (int) ($ride->actual_duration ?? $ride->estimated_duration ?? 0);
        if ($km < (float) $abuse['min_trip_km'] || $minutes < (int) $abuse['min_trip_minutes']) {
            return false;
        }

        // The same rider and captain pairing counts only a few times a day
        $day = ($ride->completed_at ?? now())->copy()->timezone(config('loyalty.timezone'));
        $samePair = Ride::where('driver_id', $ride->driver_id)->where('rider_id', $ride->rider_id)
            ->whereIn('status', [RideStatus::RideCompleted, RideStatus::Completed])
            ->where('id', '<', $ride->id)
            ->whereBetween('completed_at', [$day->copy()->startOfDay()->utc(), $day->copy()->endOfDay()->utc()])->count();

        return $samePair < (int) $abuse['max_trips_same_pair_per_day'];
    }
}
