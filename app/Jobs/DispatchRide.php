<?php

namespace App\Jobs;

use App\Enums\RideStatus;
use App\Models\Ride;
use App\Services\RideService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Offers a searching ride to the next eligible driver, or retries / gives up. */
class DispatchRide implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public int $rideId)
    {
        $this->onQueue(config('dispatch.queue', 'dispatch'));
    }

    public function handle(RideService $rides): void
    {
        $ride = Ride::find($this->rideId);
        if (! $ride || $ride->status !== RideStatus::SearchingDriver) {
            return; // accepted, cancelled or finished meanwhile
        }

        $rides->dispatchRide($ride);
    }
}
