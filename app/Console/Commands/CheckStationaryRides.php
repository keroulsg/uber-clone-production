<?php

namespace App\Console\Commands;

use App\Models\Ride;
use App\Services\RideStationaryService;
use Illuminate\Console\Command;

/** Every minute: ask a captain who has not moved on an active ride, then alert if he stays silent. */
class CheckStationaryRides extends Command
{
    protected $signature = 'rides:check-stationary';

    protected $description = 'Check captains standing still on an active ride and alert the office when one does not answer';

    public function handle(RideStationaryService $stationary): int
    {
        if (! $stationary->enabled()) {
            $this->info('Stationary check is off.');

            return self::SUCCESS;
        }

        $rides = Ride::whereIn('status', RideStationaryService::ACTIVE_VALUES)
            ->whereNotNull('stationary_since')
            ->orderBy('stationary_since')
            ->limit(500)
            ->get();

        foreach ($rides as $ride) {
            $stationary->check($ride);
        }

        $this->info("Checked {$rides->count()} active ride(s).");

        return self::SUCCESS;
    }
}
