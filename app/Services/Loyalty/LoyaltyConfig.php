<?php

namespace App\Services\Loyalty;

use App\Models\Setting;

class LoyaltyConfig
{
    /** Defaults from config/loyalty.php with the admin's overrides on top. Tier lists are replaced as a whole. */
    public static function get(): array
    {
        $base = config('loyalty');
        $raw = Setting::cached('loyalty_config');
        $override = is_string($raw) ? (json_decode($raw, true) ?: []) : (is_array($raw) ? $raw : []);

        $merged = array_replace_recursive($base, array_diff_key($override, ['rider' => 1, 'captain' => 1]));
        foreach (['rider', 'captain'] as $side) {
            $merged[$side] = array_replace($base[$side], $override[$side] ?? []);
        }

        return $merged;
    }

    public static function programsEnabled(): bool
    {
        return (bool) (self::get()['programs_enabled'] ?? false);
    }

    /** Validates an admin payload and returns only the keys we accept. */
    public static function rules(): array
    {
        return [
            'programs_enabled' => 'sometimes|boolean',
            'rider' => 'sometimes|array',
            'rider.points_per_10_egp' => 'sometimes|integer|min:0|max:100',
            'rider.expiry_months' => 'sometimes|integer|min:1|max:60',
            'rider.tiers' => 'sometimes|array|min:1|max:8',
            'rider.tiers.*.name' => 'required_with:rider.tiers|string|max:30',
            'rider.tiers.*.name_ar' => 'nullable|string|max:30',
            'rider.tiers.*.min_points' => 'required_with:rider.tiers|integer|min:0',
            'rider.tiers.*.discount_pct' => 'required_with:rider.tiers|numeric|min:0|max:30',
            'rider.tiers.*.discount_cap' => 'required_with:rider.tiers|numeric|min:0|max:500',
            'rider.tiers.*.priority_support' => 'sometimes|boolean',
            'captain' => 'sometimes|array',
            'captain.points_per_trip' => 'sometimes|integer|min:0|max:1000',
            'captain.window_days' => 'sometimes|integer|min:7|max:365',
            'captain.tiers' => 'sometimes|array|min:1|max:8',
            'captain.tiers.*.name' => 'required_with:captain.tiers|string|max:30',
            'captain.tiers.*.name_ar' => 'nullable|string|max:30',
            'captain.tiers.*.min_trips' => 'required_with:captain.tiers|integer|min:0',
            'captain.tiers.*.min_rating' => 'required_with:captain.tiers|numeric|min:0|max:5',
            'captain.tiers.*.min_acceptance' => 'required_with:captain.tiers|numeric|min:0|max:100',
            // Never more than 5 points of commission may be given away per tier
            'captain.tiers.*.commission_reduction_pct' => 'required_with:captain.tiers|numeric|min:0|max:5',
            'abuse' => 'sometimes|array',
            'abuse.min_trip_km' => 'sometimes|numeric|min:0|max:50',
            'abuse.min_trip_minutes' => 'sometimes|integer|min:0|max:120',
            'abuse.max_trips_same_pair_per_day' => 'sometimes|integer|min:1|max:50',
        ];
    }
}
