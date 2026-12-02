<?php

namespace App\Events;

use App\Models\Driver;
use App\Models\Ride;
use App\Models\Rider;
use App\Services\EtaService;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** A ride request reached this driver. Channel private-driver.{driverId}, event ride.offer. */
class RideOfferedToDriver implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public int $driverId, public Ride $ride, public int $expiresInSeconds) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('driver.'.$this->driverId)];
    }

    public function broadcastAs(): string
    {
        return 'ride.offer';
    }

    /** Everything the driver's request card needs: pickup distance/ETA, trip size, rider, countdown. */
    public static function payloadFor(Ride $ride, ?Driver $driver, int $expiresIn): array
    {
        $eta = $driver && $driver->latitude !== null
            ? app(EtaService::class)->minutes((float) $driver->latitude, (float) $driver->longitude, (float) $ride->pickup_latitude, (float) $ride->pickup_longitude)
            : null;
        $rider = $ride->rider;
        $riderProfile = $rider ? Rider::where('user_id', $rider->id)->first() : null;

        return [
            'ride_id' => $ride->id,
            'pickup' => ['address' => $ride->pickup_address, 'lat' => (float) $ride->pickup_latitude, 'lng' => (float) $ride->pickup_longitude],
            'destination' => ['address' => $ride->destination_address, 'lat' => (float) $ride->destination_latitude, 'lng' => (float) $ride->destination_longitude],
            'trip_type' => $ride->trip_type ?? 'local',
            'fare_mode' => $ride->fare_mode ?? 'fixed',
            'fare' => (float) ($ride->fare_mode === 'negotiated' ? $ride->offered_fare : $ride->agreed_fare),
            'payment_method' => $ride->payment_method,
            'trip_distance_km' => $ride->estimated_distance !== null ? (float) $ride->estimated_distance : null,
            'trip_duration_min' => $ride->estimated_duration,
            'pickup_distance_km' => $eta['km'] ?? null,
            'pickup_eta_min' => $eta['min'] ?? null,
            'rider' => $rider ? ['name' => $rider->name, 'rating' => $riderProfile?->average_rating !== null ? (float) $riderProfile->average_rating : null] : null,
            'expires_in_seconds' => $expiresIn,
            'expires_at' => now()->addSeconds($expiresIn)->toIso8601String(),
        ];
    }

    public function broadcastWith(): array
    {
        return self::payloadFor($this->ride, Driver::find($this->driverId), $this->expiresInSeconds);
    }
}
