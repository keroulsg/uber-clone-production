<?php

namespace App\Services\Routing;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/** Resolves distance and duration on the server. Clients never supply them. */
class RoutingService
{
    public function __construct(private ?RoutingProvider $provider = null) {}

    private function provider(): RoutingProvider
    {
        return $this->provider ?? match (config('routing.driver')) {
            'osrm' => new OsrmRouting,
            default => new StraightLineRouting,
        };
    }

    public function route(float $fromLat, float $fromLng, float $toLat, float $toLng): RouteResult
    {
        $key = sprintf('route:%s:%.4f,%.4f:%.4f,%.4f', config('routing.driver'), $fromLat, $fromLng, $toLat, $toLng);

        $cached = Cache::get($key);
        if ($cached instanceof RouteResult) {
            return $cached;
        }

        try {
            $result = $this->provider()->route($fromLat, $fromLng, $toLat, $toLng);
        } catch (\Throwable $e) {
            Log::warning('Routing provider failed, using straight-line fallback', ['error' => $e->getMessage()]);

            // Short cache so a provider outage does not add latency to every request, but short
            // enough that a transient blip cannot hold a straight-line price for long.
            $result = (new StraightLineRouting)->route($fromLat, $fromLng, $toLat, $toLng);
            Cache::put($key, $result, now()->addSeconds(30));

            return $result;
        }

        Cache::put($key, $result, now()->addMinutes((int) config('routing.cache_minutes', 30)));

        return $result;
    }
}
