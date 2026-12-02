<?php

namespace App\Events;

use App\Models\RideBid;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class RideBidReceived implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public RideBid $bid) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('ride.'.$this->bid->ride_id)];
    }

    public function broadcastAs(): string
    {
        return 'ride.bid';
    }

    public function broadcastWith(): array
    {
        return [
            'ride_id' => $this->bid->ride_id,
            'bid_id' => $this->bid->id,
            'amount' => (float) $this->bid->amount,
            'kind' => $this->bid->kind,
        ];
    }
}
