<?php

namespace App\Events;

use App\Models\Ride;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** A ride request reached this driver. Channel private-driver.{driverId}, event ride.offer. */
class RideOfferedToDriver implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public int $driverId, public Ride $ride, public int $expiresInSeconds) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('driver.' . $this->driverId)];
    }

    public function broadcastAs(): string
    {
        return 'ride.offer';
    }

    public function broadcastWith(): array
    {
        return [
            'ride_id' => $this->ride->id,
            'pickup' => ['address' => $this->ride->pickup_address, 'lat' => (float) $this->ride->pickup_latitude, 'lng' => (float) $this->ride->pickup_longitude],
            'destination' => ['address' => $this->ride->destination_address, 'lat' => (float) $this->ride->destination_latitude, 'lng' => (float) $this->ride->destination_longitude],
            'fare_mode' => $this->ride->fare_mode ?? 'fixed',
            'fare' => (float) ($this->ride->fare_mode === 'negotiated' ? $this->ride->offered_fare : $this->ride->agreed_fare),
            'payment_method' => $this->ride->payment_method,
            'expires_in_seconds' => $this->expiresInSeconds,
        ];
    }
}
