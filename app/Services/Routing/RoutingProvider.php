<?php

namespace App\Services\Routing;

interface RoutingProvider
{
    /** Throw on failure. */
    public function route(float $fromLat, float $fromLng, float $toLat, float $toLng): RouteResult;
}
