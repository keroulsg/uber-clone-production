<?php

namespace App\Services\Routing;

class StraightLineRouting implements RoutingProvider
{
    public static function haversineKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 6371 * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    public function route(float $fromLat, float $fromLng, float $toLat, float $toLng): RouteResult
    {
        $km = round(self::haversineKm($fromLat, $fromLng, $toLat, $toLng) * (float) config('routing.road_factor', 1.3), 2);
        $minutes = (int) max(1, ceil($km / max(1.0, (float) config('routing.avg_speed_kmh', 30)) * 60));

        return new RouteResult($km, $minutes, 'straight_line');
    }
}
