<?php

namespace App\Services;

use App\Models\ServiceArea;
use App\Services\Routing\StraightLineRouting;
use App\Services\Settings\PlatformSettings;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class ServiceAreaService
{
    /** @return Collection<int, ServiceArea> */
    public function activeAreas()
    {
        $rows = Cache::remember('service_areas:active', 60, fn () => ServiceArea::where('is_active', true)->get()->map->getAttributes()->all());

        return ServiceArea::hydrate($rows);
    }

    public static function flush(): void
    {
        Cache::forget('service_areas:active');
    }

    /** The active area containing the point, or null. */
    public function areaFor(float $lat, float $lng): ?ServiceArea
    {
        foreach ($this->activeAreas() as $area) {
            if ($area->center_latitude === null || $area->center_longitude === null) {
                continue;
            }
            $d = StraightLineRouting::haversineKm($lat, $lng, (float) $area->center_latitude, (float) $area->center_longitude);
            if ($d <= (float) $area->radius_km) {
                return $area;
            }
        }

        return null;
    }

    /**
     * Enforcement is on whenever at least one active area exists. With no areas configured
     * it stays open unless service_area.enforce_when_empty is true.
     */
    public function enforced(): bool
    {
        return $this->activeAreas()->isNotEmpty() || PlatformSettings::bool('service_area_enforce_when_empty');
    }

    public function contains(float $lat, float $lng): bool
    {
        return ! $this->enforced() || $this->areaFor($lat, $lng) !== null;
    }
}
