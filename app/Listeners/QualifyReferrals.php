<?php

namespace App\Listeners;

use App\Events\RideCompleted;
use App\Services\ReferralService;

class QualifyReferrals
{
    public function handle(RideCompleted $event): void
    {
        $ride = $event->ride->fresh(['driver']);
        $svc = app(ReferralService::class);
        $svc->qualify($ride->rider_id, $ride);
        if ($ride->driver?->user_id) {
            $svc->qualify($ride->driver->user_id, $ride);
        }
    }
}
