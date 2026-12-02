<?php

namespace App\Services;

use App\Models\VehicleType;
use App\Repositories\DriverRepository;

/** Pickup ETAs from driver positions. Straight line times the road factor at the configured city speed. */
class EtaService
{
    public function __construct(private DriverRepository $drivers) {}

    public function minutes(float $fromLat, float $fromLng, float $toLat, float $toLng): array
    {
        $km = $this->km($fromLat, $fromLng, $toLat, $toLng) * (float) config('routing.road_factor', 1.3);
        $min = (int) max(1, ceil($km / max(1.0, (float) config('routing.avg_speed_kmh', 30)) * 60));

        return ['km' => round($km, 2), 'min' => $min];
    }

    /** Nearest eligible driver for a vehicle type: {eta_min, distance_km, nearby_count}, or nulls when none. */
    public function nearestFor(float $lat, float $lng, int $vehicleTypeId): array
    {
        $radius = (float) config('dispatch.eta_radius_km', 10);
        $near = $this->drivers->findEligibleForRide($lat, $lng, $vehicleTypeId)
            ->filter(fn ($d) => $d->latitude !== null && $this->km($lat, $lng, (float) $d->latitude, (float) $d->longitude) <= $radius)
            ->values();
        if ($near->isEmpty()) {
            return ['eta_min' => null, 'distance_km' => null, 'nearby_count' => 0];
        }
        $d = $near->first();
        $e = $this->minutes((float) $d->latitude, (float) $d->longitude, $lat, $lng);

        return ['eta_min' => $e['min'], 'distance_km' => $e['km'], 'nearby_count' => $near->count()];
    }

    private function km(float $a, float $b, float $c, float $d): float
    {
        $dLat = deg2rad($c - $a);
        $dLng = deg2rad($d - $b);
        $h = sin($dLat / 2) ** 2 + cos(deg2rad($a)) * cos(deg2rad($c)) * sin($dLng / 2) ** 2;

        return 6371 * 2 * atan2(sqrt($h), sqrt(1 - $h));
    }
}
