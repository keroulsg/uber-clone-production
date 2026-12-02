<?php

namespace App\Console\Commands;

use App\Models\RecurringRide;
use App\Services\RecurringRideService;
use Illuminate\Console\Command;

class GenerateRecurringRides extends Command
{
    protected $signature = 'rides:generate-recurring';

    protected $description = 'Create scheduled rides for recurring templates over the booking window';

    public function handle(RecurringRideService $svc): int
    {
        $n = 0;
        RecurringRide::where('is_active', true)->chunkById(100, function ($rows) use ($svc, &$n) {
            foreach ($rows as $t) {
                $n += $svc->generate($t);
            }
        });
        $this->info("Created {$n} recurring ride(s).");

        return self::SUCCESS;
    }
}
