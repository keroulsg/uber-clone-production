<?php

namespace Database\Seeders;

use App\Services\Settings\PlatformSettings;
use Illuminate\Database\Seeder;

/**
 * Gives every setting in config/platform_settings.php a row, so the admin settings page opens
 * with real values instead of empty boxes. Safe to run again: a saved value is never overwritten.
 */
class PlatformSettingsSeeder extends Seeder
{
    public function run(): void
    {
        $created = PlatformSettings::seedDefaults();

        if ($this->command) {
            $this->command->info("Platform settings: {$created} created, the rest already had a value.");
        }
    }
}
