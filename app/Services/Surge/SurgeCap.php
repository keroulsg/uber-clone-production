<?php

namespace App\Services\Surge;

use App\Models\Setting;

/**
 * The highest multiplier anyone may be charged. An admin can change it from the settings page
 * (setting max_surge_multiplier); otherwise the config value applies. Nothing can go above it,
 * not a demand spike and not a hand-set override.
 */
class SurgeCap
{
    public static function multiplier(): float
    {
        // surge_max_multiplier is the key the admin panel already shows; max_surge_multiplier is accepted too.
        foreach (['surge_max_multiplier', 'max_surge_multiplier'] as $key) {
            $setting = Setting::cached($key);
            if ($setting !== null && $setting !== '') {
                $value = (float) $setting;
                if ($value >= 1.0) {
                    return $value;
                }
            }
        }

        return (float) config('pricing.max_surge', 3.0);
    }
}
