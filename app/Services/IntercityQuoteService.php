<?php

namespace App\Services;

use App\Models\IntercityRoute;
use App\Models\Setting;
use App\Models\VehicleType;
use App\Services\Routing\RoutingService;

/** Prices an inter-governorate trip from real distance and time with the in-city fare formula, plus demand pricing at the pickup point. */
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

        return $this->price($type, $km, $min, $provider, $route, app(FareQuoteService::class)->surgeAt($pLat, $pLng));
    }

    /** Price from a known distance (used for the route list, no network call and no live demand). */
    public function priceStored(VehicleType $type, IntercityRoute $route): array
    {
        $km = (float) $route->distance_km;
        $min = (int) max(1, round($km / (float) config('intercity.avg_speed_kmh', 70) * 60));

        return $this->price($type, $km, $min, 'route_table', $route, 1.0);
    }

    /**
     * formula = distance and time with the same fare formula as in-city trips (default).
     * route = the stored price on the route. max = the higher of the two.
     * The admin setting wins over the config value, so it can be changed without a deploy.
     */
    public function pricingMode(): string
    {
        $setting = Setting::cached('intercity_pricing');
        $mode = is_string($setting) && $setting !== '' ? $setting : (string) config('intercity.pricing', 'formula');

        return in_array($mode, ['formula', 'route', 'max'], true) ? $mode : 'formula';
    }

    private function price(VehicleType $type, float $km, int $min, string $provider, ?IntercityRoute $route, float $surge = 1.0): array
    {
        $fare = $this->fareCalc->calculateEstimatedFare($type, $km, $min);
        $formula = (float) $fare['total_fare'];
        $stored = $route ? (float) $route->price : 0.0;
        [$total, $source] = match ($this->pricingMode()) {
            'route' => $route ? [$stored, 'route'] : [$formula, 'formula'],
            'max' => $stored > $formula ? [$stored, 'route_minimum'] : [$formula, 'formula'],
            default => [$formula, 'formula'],
        };

        // Demand pricing applies to a calculated fare, the same way it does in the city.
        $surge = $source === 'formula' ? max(1.0, $surge) : 1.0;
        $total = round($total * $surge, 2);
        $fare['total_fare'] = $total;

        return [
            'fare' => $total, 'distance_km' => round($km, 1), 'duration_min' => $min,
            'route_provider' => $provider, 'price_source' => $source, 'surge_multiplier' => $surge,
            'breakdown' => $fare, 'approximate' => $provider === 'straight_line',
        ];
    }
}
