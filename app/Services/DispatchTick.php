<?php

namespace App\Services;

use App\Enums\RideStatus;
use App\Models\Ride;
use App\Models\RideDriverOffer;
use Illuminate\Support\Facades\Cache;

/**
 * Shared hosting runs no queue worker and no scheduler, so the queued ExpireRideOffer and
 * DispatchRide jobs never fire. Clients already poll the API every few seconds, so the work
 * those jobs would do runs here instead, at most once every two seconds across all requests.
 */
class DispatchTick
{
    public function run(bool $force = false): void
    {
        // Polls are throttled; a captain going online is a one-off and runs straight away
        if (! $force && ! Cache::add('dispatch:tick:window', 1, now()->addSeconds(2))) {
            return;
        }

        try {
            $this->expireOffers();
            $this->retrySearching($force);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Offers nobody answered: expire them and hand the ride to the next captain. */
    private function expireOffers(): void
    {
        $rides = app(RideService::class);

        $stale = RideDriverOffer::with('ride')
            ->where('status', 'pending')
            ->where('created_at', '<', now()->subSeconds(10))
            ->limit(25)
            ->get();

        $next = [];
        foreach ($stale as $offer) {
            $ride = $offer->ride;
            if (! $ride) {
                $offer->update(['status' => 'expired']);

                continue;
            }
            if ($offer->created_at->diffInSeconds(now()) < $rides->offerTtl($ride)) {
                continue;
            }
            $offer->update(['status' => 'expired']);
            if ($ride->status === RideStatus::SearchingDriver) {
                $next[$ride->id] = $ride;
            }
        }

        foreach ($next as $ride) {
            $rides->dispatchRide($ride);
        }
    }

    /** A ride booked while no captain was online: offer it again now that one is. */
    private function retrySearching(bool $force = false): void
    {
        $rides = app(RideService::class);
        $retry = (int) config('dispatch.retry_interval_seconds', 15);
        $window = (int) config('dispatch.search_window_seconds', 300);

        $candidates = Ride::where('status', RideStatus::SearchingDriver)
            ->where('created_at', '>', now()->subSeconds($window + 120))
            ->when(! $force, fn ($q) => $q->where('created_at', '<', now()->subSeconds($retry)))
            ->whereDoesntHave('offers', fn ($q) => $q->where('status', 'pending'))
            ->limit(10)
            ->get();

        foreach ($candidates as $ride) {
            $rides->dispatchRide($ride);
        }
    }
}
