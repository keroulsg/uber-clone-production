<?php

namespace App\Services;

use App\Enums\RideStatus;
use App\Models\Ride;
use App\Models\TripShare;
use Illuminate\Support\Str;

/** Read-only live trip link for people outside the app. Exposes the minimum a worried contact needs. */
class TripShareService
{
    public function userInRide(int $userId, Ride $ride): bool
    {
        return $ride->rider_id === $userId || ($ride->driver_id !== null && $ride->driver?->user_id === $userId);
    }

    public function create(Ride $ride, int $userId): TripShare
    {
        // One live link per user and ride: reuse it
        $existing = TripShare::where('ride_id', $ride->id)->where('user_id', $userId)->whereNull('revoked_at')->where('expires_at', '>', now())->first();
        if ($existing) {
            return $existing;
        }

        return TripShare::create([
            'ride_id' => $ride->id,
            'user_id' => $userId,
            'token' => Str::random(40),
            'expires_at' => now()->addHours((int) config('safety.share_hours', 12)),
        ]);
    }

    public function url(TripShare|string $share): string
    {
        $token = $share instanceof TripShare ? $share->token : $share;

        return rtrim((string) (config('safety.share_base_url') ?: url('/api/v1/trip-share')), '/') . '/' . $token;
    }

    public function view(TripShare $share): array
    {
        $ride = $share->ride()->with('driver.user', 'vehicle')->first();
        $active = in_array($ride->status, [RideStatus::DriverAssigned, RideStatus::DriverArrived, RideStatus::RideStarted], true);
        $driver = $ride->driver;

        return [
            'status' => $ride->status->value,
            'live' => $active,
            'pickup_address' => $ride->pickup_address,
            'destination_address' => $ride->destination_address,
            'driver' => $driver ? [
                'first_name' => Str::of((string) $driver->user?->name)->before(' ')->toString(),
                'vehicle' => $ride->vehicle ? trim(($ride->vehicle->color ?? '') . ' ' . ($ride->vehicle->make ?? '') . ' ' . ($ride->vehicle->model ?? '')) : null,
                'license_plate' => $ride->vehicle?->license_plate,
                // Position only while the trip is live
                'location' => $active && $driver->latitude !== null ? ['lat' => (float) $driver->latitude, 'lng' => (float) $driver->longitude] : null,
            ] : null,
            'expires_at' => $share->expires_at->toISOString(),
        ];
    }
}
