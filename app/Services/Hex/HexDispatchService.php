<?php

namespace App\Services\Hex;

use App\Models\Driver;
use App\Services\Routing\StraightLineRouting;
use Illuminate\Support\Collection;

/** Nearest online drivers found ring by ring around the pickup hex. */
class HexDispatchService
{
    public function __construct(private HexGrid $grid) {}

    /** Returns null when the hex search finds nobody, so callers fall back to the radius search. */
    public function nearest(float $lat, float $lng, int $limit = 20): ?Collection
    {
        $maxRings = (int) config('hex.dispatch_rings', 3);
        $byCell = [];
        Driver::online()->whereNotNull('latitude')->get()->each(function ($d) use (&$byCell) {
            $byCell[$this->grid->cell((float) $d->latitude, (float) $d->longitude)][] = $d;
        });
        $origin = $this->grid->cell($lat, $lng);
        $found = collect();
        for ($k = 0; $k <= $maxRings; $k++) {
            foreach ($this->grid->disk($origin, $k) as $cell) {
                foreach ($byCell[$cell] ?? [] as $d) {
                    $found->put($d->id, $d);
                }
            }
            // One extra ring after the first hit so a closer driver just across a border is not missed
            if ($found->isNotEmpty() && $k >= 1) {
                break;
            }
        }
        if ($found->isEmpty()) {
            return null;
        }

        return $found->sortBy(fn ($d) => StraightLineRouting::haversineKm($lat, $lng, (float) $d->latitude, (float) $d->longitude))
            ->take($limit)->values();
    }
}
