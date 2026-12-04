<?php

namespace App\Services;

use App\Models\IntercityRoute;
use App\Models\VehicleType;
use App\Services\Routing\RoutingService;

/** Prices an inter-governorate trip from real distance and time with the in-city fare formula. No surge, peak or night. */
class IntercityQuoteService
{
    public function __construct(private RoutingService $routing, private FareCalculationService $fareCalc) {}

    /** @return array<string, mixed> */
    public function quote(VehicleType $type, float $pLat, float $pLng, float $dLat, float $dLng, ?IntercityRoute $route = null): array
    {
        $r = $this->routing->route($pLat, $pLng, $dLat, $dLng);
        $km = $r->distanceKm;
        $min = $r->durationMin;
        $provider = $r->provider;
        // A straight-line guess is poor over hundreds of km: prefer the admin-checked road distance of the route
        if ($provider === 'straight_line' && $route?->distance_km) {
            $km = (float) $route->distance_km;
            $min = (int) max(1, round($km / (float) config('intercity.avg_speed_kmh', 70) * 60));
            $provider = 'route_table';
        }

        return $this->price($type, $km, $min, $provider, $route);
    }

    /** Price from a known distance (used for the route list, no network call). */
    public function priceStored(VehicleType $type, IntercityRoute $route): array
    {
        $km = (float) $route->distance_km;
        $min = (int) max(1, round($km / (float) config('intercity.avg_speed_kmh', 70) * 60));

        return $this->price($type, $km, $min, 'route_table', $route);
    }

    private function price(VehicleType $type, float $km, int $min, string $provider, ?IntercityRoute $route): array
    {
        $fare = $this->fareCalc->calculateEstimatedFare($type, $km, $min);
        $formula = (float) $fare['total_fare'];
        $stored = $route ? (float) $route->price : 0.0;
        [$total, $source] = match (config('intercity.pricing')) {
            'route' => $route ? [$stored, 'route'] : [$formula, 'formula'],
            'max' => $stored > $formula ? [$stored, 'route_minimum'] : [$formula, 'formula'],
            default => [$formula, 'formula'],
        };
        $fare['total_fare'] = round($total, 2);

        return [
            'fare' => round($total, 2), 'distance_km' => round($km, 1), 'duration_min' => $min,
            'route_provider' => $provider, 'price_source' => $source, 'breakdown' => $fare,
            'approximate' => $provider === 'straight_line',
        ];
    }
}
