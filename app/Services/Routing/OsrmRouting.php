<?php

namespace App\Services\Routing;

use Illuminate\Support\Facades\Http;

/** Works with any OSRM-compatible server (self-hosted recommended for production). */
class OsrmRouting implements RoutingProvider
{
    public function route(float $fromLat, float $fromLng, float $toLat, float $toLng): RouteResult
    {
        $base = rtrim((string) config('routing.osrm.base_url'), '/');
        $url = sprintf('%s/route/v1/driving/%F,%F;%F,%F', $base, $fromLng, $fromLat, $toLng, $toLat);

        $response = Http::timeout((int) config('routing.osrm.timeout', 3))
            ->get($url, ['overview' => 'false'])
            ->throw()
            ->json();

        $route = $response['routes'][0] ?? null;
        if (($response['code'] ?? null) !== 'Ok' || ! $route) {
            throw new \RuntimeException('OSRM returned no route');
        }

        return new RouteResult(
            round($route['distance'] / 1000, 2),
            (int) max(1, ceil($route['duration'] / 60)),
            'osrm',
        );
    }
}
