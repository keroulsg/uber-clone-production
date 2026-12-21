<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The owner's decisions, applied to a database that is already running.
 *
 * Changing a default in config/platform_settings.php only helps a fresh install: the settings table
 * keeps whatever was saved on the live site. This moves the saved rows the decisions changed, and
 * touches nothing else. Nothing is deleted, so it can be run on real data.
 */
return new class extends Migration
{
    /** The old value => the value the owner decided. */
    private const MOVES = [
        // Decision: the commission is 10%, not 15%.
        'default_commission_rate' => ['15', '10'],
        'company_commission_rate' => ['15', '10'],
        // Decision: the captain selfie check is on.
        'selfie_check_required' => ['0', '1'],
    ];

    public function up(): void
    {
        foreach (self::MOVES as $key => [$old, $new]) {
            DB::table('settings')
                ->where('key', $key)
                ->whereIn('value', [$old, (string) (float) $old])
                ->update(['value' => $new, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // One-way: the old commission and the off selfie are not something to go back to by accident.
    }
};
