<?php

namespace App\Services\Routing;

class RouteResult
{
    public function __construct(
        public readonly float $distanceKm,
        public readonly int $durationMin,
        public readonly string $provider,
        public readonly ?string $polyline = null,
    ) {}
}
