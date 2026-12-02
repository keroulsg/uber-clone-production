<?php

namespace App\Services;

use App\Enums\RideStatus;
use App\Models\RecurringRide;
use App\Models\Ride;
use App\Models\RideStatusHistory;
use App\Models\VehicleType;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class RecurringRideService
{
    public const TZ = 'Africa/Cairo';

    /** Pickup times a template produces between now and the horizon. */
    public function occurrences(RecurringRide $t, Carbon $from, Carbon $to): array
    {
        $out = [];
        $day = $from->copy()->setTimezone(self::TZ)->startOfDay();
        [$h, $m] = array_map('intval', explode(':', $t->time_of_day));
        for (; $day->lte($to); $day->addDay()) {
            if ($day->lt($t->starts_on->copy()->startOfDay()) || ($t->ends_on && $day->gt($t->ends_on->copy()->endOfDay()))) {
                continue;
            }
            if ($t->frequency === 'weekly' && ! in_array($day->dayOfWeek, $t->weekdays ?? [], true)) {
                continue;
            }
            $at = $day->copy()->setTime($h, $m)->utc();
            if ($at->gte($from) && $at->lte($to)) {
                $out[] = $at;
            }
        }

        return $out;
    }

    /** Creates the scheduled rides that do not exist yet. Safe to run repeatedly. Returns how many were created. */
    public function generate(RecurringRide $t): int
    {
        $min = now()->addMinutes((int) config('scheduling.min_lead_minutes', 15));
        $horizon = now()->addDays((int) config('scheduling.max_lead_days', 7));
        $type = VehicleType::find($t->vehicle_type_id);
        if (! $type || $t->is_active === false) {
            return 0;
        }
        $created = 0;
        foreach ($this->occurrences($t, $min, $horizon) as $at) {
            if (Ride::where('recurring_ride_id', $t->id)->where('scheduled_at', $at)->exists()) {
                continue;
            }
            $areas = app(ServiceAreaService::class);
            if (! $areas->contains((float) $t->pickup_latitude, (float) $t->pickup_longitude) || ! $areas->contains((float) $t->destination_latitude, (float) $t->destination_longitude)) {
                continue;
            }
            $q = app(FareQuoteService::class)->quote($type, (float) $t->pickup_latitude, (float) $t->pickup_longitude, (float) $t->destination_latitude, (float) $t->destination_longitude, false, $at);
            try {
                $ride = Ride::create([
                    'booking_id' => 'RIDE-'.strtoupper(Str::random(10)),
                    'rider_id' => $t->rider_id,
                    'recurring_ride_id' => $t->id,
                    'pickup_latitude' => $t->pickup_latitude, 'pickup_longitude' => $t->pickup_longitude, 'pickup_address' => $t->pickup_address,
                    'destination_latitude' => $t->destination_latitude, 'destination_longitude' => $t->destination_longitude, 'destination_address' => $t->destination_address,
                    'vehicle_type_id' => $t->vehicle_type_id,
                    'payment_method' => $t->payment_method,
                    'status' => RideStatus::Scheduled,
                    'scheduled_at' => $at,
                    'estimated_fare' => $q['fare']['total_fare'], 'agreed_fare' => $q['fare']['total_fare'], 'fare_mode' => 'fixed',
                    'surge_multiplier' => $q['surge_multiplier'],
                    'estimated_distance' => $q['distance_km'], 'estimated_duration' => $q['duration_min'],
                    'pricing_snapshot' => ['kind' => 'metered', 'recurring' => true, 'quoted_at' => now()->toIso8601String(), 'breakdown' => $q['fare'],
                        'distance_km' => $q['distance_km'], 'duration_min' => $q['duration_min'], 'surge_multiplier' => $q['surge_multiplier']],
                ]);
            } catch (UniqueConstraintViolationException) {
                continue; // another run made it first
            }
            RideStatusHistory::create(['ride_id' => $ride->id, 'status' => RideStatus::Scheduled->value, 'created_at' => now()]);
            $created++;
        }

        return $created;
    }
}
