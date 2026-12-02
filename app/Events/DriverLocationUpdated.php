<?php

namespace App\Events;

use App\Models\Driver;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** Live position for the rider during a trip, pushed over WebSocket (Reverb). */
class DriverLocationUpdated implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public string $queue = 'broadcasts';

    public function __construct(
        public Driver $driver,
        public float $latitude,
        public float $longitude,
        public ?float $heading = null,
        public ?int $rideId = null,
    ) {}

    public function broadcastOn(): array
    {
        return array_filter([
            $this->rideId ? new PrivateChannel('ride.' . $this->rideId) : null,
            new PrivateChannel('driver.location.' . $this->driver->id),
        ]);
    }

    public function broadcastAs(): string
    {
        return 'driver.location';
    }

    public function broadcastWith(): array
    {
        return [
            'driver_id' => $this->driver->id,
            'ride_id' => $this->rideId,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'heading' => $this->heading,
            'ts' => now()->timestamp,
        ];
    }
}
