<?php

namespace App\Services;

use App\Enums\RideStatus;
use App\Models\Driver;
use App\Models\Notification;
use App\Models\Ride;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * "Is the captain still in the car?" On an active ride, a captain who has not moved for
 * ride_safety.stationary_minutes is asked to confirm from his own app. No answer within
 * ride_safety.answer_minutes and the office and the rider are told. A red light, a queue or
 * crawling traffic never reaches this: any real movement resets the clock.
 */
class RideStationaryService
{
    /** Rides a captain is actually on. Nothing else is tracked. */
    public const ACTIVE_VALUES = ['driver_assigned', 'driver_arrived', 'ride_started'];

    public function enabled(): bool
    {
        return (bool) config('ride_safety.stationary_enabled', true);
    }

    /** Is this a ride the captain is actually on? Nothing else is tracked. */
    public function isActive(Ride $ride): bool
    {
        return in_array($this->statusOf($ride), self::ACTIVE_VALUES, true);
    }

    /** A location ping from the captain. Moving resets the clock; standing still lets it run. */
    public function onFix(Driver $driver, float $lat, float $lng): void
    {
        if (! $this->enabled()) {
            return;
        }

        $ride = $this->activeRideFor((int) $driver->id);
        if (! $ride) {
            return;
        }

        $spotLat = $this->raw($ride, 'stationary_lat');
        $spotLng = $this->raw($ride, 'stationary_lng');

        if ($spotLat === null || $spotLng === null) {
            $this->restart($ride, $lat, $lng);

            return;
        }

        if ($this->meters((float) $spotLat, (float) $spotLng, $lat, $lng) >= $this->minutes('movement_meters', 30)) {
            $this->restart($ride, $lat, $lng);
        }
    }

    /** Called by the scheduler for every active ride: ask the captain, then alert if he stays silent. */
    public function check(Ride $ride): void
    {
        if (! $this->enabled() || ! $this->isActive($ride)) {
            return;
        }

        $since = $this->timeOf($ride, 'stationary_since');
        if (! $since) {
            return;
        }

        $prompted = $this->timeOf($ride, 'stationary_prompt_at');

        if (! $prompted) {
            if ($since->diffInSeconds(now()) >= $this->minutes('stationary_minutes', 10) * 60) {
                $this->prompt($ride);
            }

            return;
        }

        if ($this->timeOf($ride, 'stationary_ack_at') || $this->timeOf($ride, 'stationary_alert_at')) {
            return;
        }

        if ($prompted->diffInSeconds(now()) >= $this->minutes('answer_minutes', 2) * 60) {
            $this->alert($ride);
        }
    }

    /** The captain answered: he is with the rider, so the clock starts again. */
    public function ack(Ride $ride): Ride
    {
        $ride->forceFill([
            'stationary_ack_at' => now(),
            'stationary_since' => now(),
            'stationary_lat' => null,
            'stationary_lng' => null,
            'stationary_prompt_at' => null,
            'stationary_alert_at' => null,
        ])->save();

        return $ride->fresh();
    }

    /** What the captain's app shows about the check on this ride. */
    public function state(Ride $ride): array
    {
        $since = $this->timeOf($ride, 'stationary_since');

        return [
            'enabled' => $this->enabled(),
            'stationarySince' => $since?->toIso8601String(),
            'promptedAt' => $this->timeOf($ride, 'stationary_prompt_at')?->toIso8601String(),
            'answeredAt' => $this->timeOf($ride, 'stationary_ack_at')?->toIso8601String(),
            'alertedAt' => $this->timeOf($ride, 'stationary_alert_at')?->toIso8601String(),
            'stationaryMinutes' => $since ? (int) floor($since->diffInSeconds(now()) / 60) : 0,
            'promptAfterMinutes' => $this->minutes('stationary_minutes', 10),
            'answerMinutes' => $this->minutes('answer_minutes', 2),
        ];
    }

    private function activeRideFor(int $driverId): ?Ride
    {
        return Ride::where('driver_id', $driverId)
            ->whereIn('status', self::ACTIVE_VALUES)
            ->latest('id')
            ->first();
    }

    private function restart(Ride $ride, float $lat, float $lng): void
    {
        $ride->forceFill([
            'stationary_since' => now(),
            'stationary_lat' => $lat,
            'stationary_lng' => $lng,
            'stationary_prompt_at' => null,
            'stationary_ack_at' => null,
            'stationary_alert_at' => null,
        ])->save();
    }

    private function prompt(Ride $ride): void
    {
        $ride->forceFill(['stationary_prompt_at' => now()])->save();

        $driverUserId = $ride->driver_id
            ? Driver::whereKey($ride->driver_id)->value('user_id')
            : null;

        if (! $driverUserId) {
            return;
        }

        $this->notify((int) $driverUserId, 'stationary_check', [
            'ride_id' => $ride->id,
            'requires_answer' => true,
            'sound' => 'alert',
            'answer_minutes' => $this->minutes('answer_minutes', 2),
            'message' => 'You have not moved for a while. Are you still with the rider? Tap to confirm.',
        ]);
    }

    private function alert(Ride $ride): void
    {
        $ride->forceFill(['stationary_alert_at' => now()])->save();

        $since = $this->timeOf($ride, 'stationary_since');
        $minutes = $since
            ? (int) round($since->diffInSeconds(now()) / 60)
            : $this->minutes('stationary_minutes', 10);

        $captainUserId = $ride->driver_id
            ? Driver::whereKey($ride->driver_id)->value('user_id')
            : null;
        $captainName = $captainUserId ? User::whereKey($captainUserId)->value('name') : null;

        foreach ($this->adminUserIds() as $adminId) {
            $this->notify($adminId, 'stationary_alert', [
                'ride_id' => $ride->id,
                'driver' => $captainName,
                'minutes' => $minutes,
                'message' => 'Captain has not moved for '.$minutes.' minutes on ride #'.$ride->id.' and did not answer the check.',
            ]);
        }

        if (! $ride->rider_id) {
            return;
        }

        $this->notify((int) $ride->rider_id, $ride->unaccompanied_child ? 'stationary_alert_guardian' : 'stationary_alert_rider', [
            'ride_id' => $ride->id,
            'minutes' => $minutes,
            'message' => $ride->unaccompanied_child
                ? 'The captain has not moved for a while and did not answer our check. The office has been told and is looking at your child\'s ride now.'
                : 'The captain has not moved for a while. The office has been told and is looking at your ride now.',
        ]);
    }

    /** @return int[] */
    private function adminUserIds(): array
    {
        return User::whereHas('roles', fn ($q) => $q->whereIn('name', ['admin', 'super-admin']))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function statusOf(Ride $ride): string
    {
        $status = $this->raw($ride, 'status');

        return $status instanceof RideStatus ? $status->value : (string) $status;
    }

    private function timeOf(Ride $ride, string $column): ?Carbon
    {
        $value = $this->raw($ride, $column);
        if ($value === null || $value === '') {
            return null;
        }

        return $value instanceof \DateTimeInterface ? Carbon::instance($value) : Carbon::parse((string) $value);
    }

    /** The stored value as it is, without the model's casts getting in the way of reading it. */
    private function raw(Ride $ride, string $column): mixed
    {
        return $ride->getAttributes()[$column] ?? null;
    }

    private function minutes(string $key, int $default): int
    {
        return (int) config('ride_safety.'.$key, $default);
    }

    private function meters(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earth = 6371000;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * $earth * asin(min(1, sqrt($a)));
    }

    private function notify(int $userId, string $type, array $data): void
    {
        Notification::create([
            'type' => $type,
            'notifiable_type' => User::class,
            'notifiable_id' => $userId,
            'data' => $data,
        ]);
    }
}
