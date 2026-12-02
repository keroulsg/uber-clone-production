<?php

namespace App\Jobs;

use App\Models\RideDriverOffer;
use App\Services\RideService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Runs when an offer's time is up. If the driver never answered, expire it and move on. */
class ExpireRideOffer implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public int $offerId)
    {
        $this->onQueue(config('dispatch.queue', 'dispatch'));
    }

    public function handle(RideService $rides): void
    {
        $offer = RideDriverOffer::find($this->offerId);
        if (! $offer || $offer->status !== 'pending') {
            return;
        }

        // A sync queue ignores delays; never expire an offer that is still inside its window
        if ($offer->created_at->diffInSeconds(now()) < ($offer->ride ? $rides->offerTtl($offer->ride) : (int) config('dispatch.offer_ttl_seconds', 60)) - 1) {
            return;
        }

        $offer->update(['status' => 'expired']);

        $ride = $offer->ride;
        if ($ride) {
            $rides->dispatchRide($ride);
        }
    }
}
