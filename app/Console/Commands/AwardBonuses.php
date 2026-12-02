<?php

namespace App\Console\Commands;

use App\Models\Driver;
use App\Services\Loyalty\BonusService;
use App\Services\Loyalty\LoyaltyService;
use Illuminate\Console\Command;

class AwardBonuses extends Command
{
    protected $signature = 'bonuses:award';

    protected $description = 'Award reached trip bonuses (idempotent), refresh captain tiers and expire old loyalty points';

    public function handle(BonusService $bonuses, LoyaltyService $loyalty): int
    {
        $awarded = 0;
        Driver::where('is_active', true)->chunkById(200, function ($drivers) use ($bonuses, $loyalty, &$awarded) {
            foreach ($drivers as $driver) {
                $awarded += $bonuses->evaluate($driver);
                $loyalty->refreshCaptainTier($driver);
            }
        });
        $expired = $loyalty->expirePoints();
        $this->info("Awarded {$awarded} bonuses, expired {$expired} point batches.");

        return self::SUCCESS;
    }
}
