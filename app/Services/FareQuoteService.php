<?php

namespace App\Services;

use App\Models\SurgeZone;
use App\Models\VehicleType;
use App\Services\Hex\HexSurgeService;
use App\Services\Routing\RoutingService;
use App\Services\Routing\StraightLineRouting;
use App\Services\Surge\SurgeCap;
use Carbon\Carbon;

/**
 * Single place that prices a trip. Distance, duration, surge, peak and night all come
 * from the server. Nothing in a request body can change the fare.
 */
class FareQuoteService
{
    public function __construct(
        private RoutingService $routing,
        private FareCalculationService $fareCalc,
    ) {}

    public function quote(
        VehicleType $vehicleType,
        float $pickupLat,
        float $pickupLng,
        float $destLat,
        float $destLng,
        bool $femaleDriver = false,
        ?Carbon $at = null,
    ): array {
        $route = $this->routing->route($pickupLat, $pickupLng, $destLat, $destLng);
        $at = ($at ?? now())->copy()->setTimezone(config('pricing.timezone', 'Africa/Cairo'));

        $surge = $this->surgeAt($pickupLat, $pickupLng);
        $timeSurcharges = (bool) config('pricing.time_surcharges_enabled', true);
        $isNight = $timeSurcharges && $this->inWindow($at, config('pricing.night_window'));
        $isPeak = $timeSurcharges && collect(config('pricing.peak_windows', []))->contains(fn ($w) => $this->inWindow($at, $w));

        $fare = $this->fareCalc->calculateEstimatedFare(
            $vehicleType,
            $route->distanceKm,
            $route->durationMin,
            null,
            null,
            $surge,
            $isPeak,
            $isNight,
            $femaleDriver,
        );

        return [
            'distance_km' => $route->distanceKm,
            'duration_min' => $route->durationMin,
            'route_provider' => $route->provider,
            'surge_multiplier' => $surge,
            'is_peak' => $isPeak,
            'is_night' => $isNight,
            'fare' => $fare,
        ];
    }

    public function surgeAt(float $lat, float $lng): float
    {
        $multiplier = 1.0;
        foreach (SurgeZone::where('is_active', true)->get() as $zone) {
            if ($zone->center_latitude === null || $zone->center_longitude === null) {
                continue;
            }
            $d = StraightLineRouting::haversineKm($lat, $lng, (float) $zone->center_latitude, (float) $zone->center_longitude);
            if ($d <= (float) $zone->radius_km) {
                $multiplier = max($multiplier, (float) $zone->multiplier);
            }
        }

        // Hex-grid surge from live demand and supply, plus admin overrides
        $multiplier = max($multiplier, app(HexSurgeService::class)->multiplierAt($lat, $lng));

        // Hard cap so a bad admin value cannot overcharge riders
        return min($multiplier, SurgeCap::multiplier());
    }

    private function inWindow(Carbon $at, array $window): bool
    {
        [$from, $to] = $window;
        $t = $at->format('H:i');

        return $from <= $to ? ($t >= $from && $t < $to) : ($t >= $from || $t < $to);
    }
}
