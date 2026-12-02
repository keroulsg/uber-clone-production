<?php

namespace App\Services\Hex;

use App\Enums\RideStatus;
use App\Models\Driver;
use App\Models\HexSurgeOverride;
use App\Models\Ride;
use Illuminate\Support\Facades\Cache;

class HexSurgeService
{
    public function __construct(private HexGrid $grid) {}

    /** Live demand (open requests) and supply (online drivers) per cell. */
    public function stats(): array
    {
        $ttl = (int) config('hex.stats_ttl_seconds', 0);
        if ($ttl <= 0) {
            return $this->computeStats();
        }

        // Many riders open the map at once: share one computed snapshot instead of hitting the database per request
        return Cache::remember('hex:stats', $ttl, fn () => $this->computeStats());
    }

    private function computeStats(): array
    {
        $since = now()->subMinutes((int) config('hex.demand_window_min', 10));
        $cells = [];
        Ride::where('status', RideStatus::SearchingDriver)->where('created_at', '>=', $since)
            ->get(['pickup_latitude', 'pickup_longitude'])
            ->each(function ($r) use (&$cells) {
                if ($r->pickup_latitude === null) {
                    return;
                }
                $c = $this->grid->cell((float) $r->pickup_latitude, (float) $r->pickup_longitude);
                $cells[$c]['demand'] = ($cells[$c]['demand'] ?? 0) + 1;
            });
        Driver::online()->whereNotNull('latitude')->get(['latitude', 'longitude'])
            ->each(function ($d) use (&$cells) {
                $c = $this->grid->cell((float) $d->latitude, (float) $d->longitude);
                $cells[$c]['supply'] = ($cells[$c]['supply'] ?? 0) + 1;
            });

        return $cells;
    }

    public function computed(int $demand, int $supply): float
    {
        if (! config('hex.surge_enabled', true) || $demand < (int) config('hex.min_demand', 3)) {
            return 1.0;
        }
        $ratio = $demand / max($supply, 1);
        $m = 1.0;
        foreach (config('hex.steps', []) as [$min, $mult]) {
            if ($ratio >= $min) {
                $m = max($m, (float) $mult);
            }
        }

        return $m;
    }

    private function overrides(): array
    {
        return HexSurgeOverride::where('is_active', true)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->pluck('multiplier', 'cell')->map(fn ($v) => (float) $v)->all();
    }

    /** Final multiplier per cell (override wins over computed when higher), capped. */
    public function multipliers(?array $stats = null): array
    {
        $stats ??= $this->stats();
        $over = $this->overrides();
        $cap = (float) config('pricing.max_surge', 3.0);
        $out = [];
        foreach (array_unique(array_merge(array_keys($stats), array_keys($over))) as $cell) {
            $s = $stats[$cell] ?? [];
            $m = max($this->computed((int) ($s['demand'] ?? 0), (int) ($s['supply'] ?? 0)), $over[$cell] ?? 1.0);
            $out[$cell] = [
                'multiplier' => min($m, $cap),
                'demand' => (int) ($s['demand'] ?? 0),
                'supply' => (int) ($s['supply'] ?? 0),
                'override' => $over[$cell] ?? null,
            ];
        }

        return $out;
    }

    public function multiplierAt(float $lat, float $lng): float
    {
        $cell = $this->grid->cell($lat, $lng);
        $over = $this->overrides()[$cell] ?? 1.0;
        $demand = 0;
        $supply = 0;
        if (config('hex.surge_enabled', true)) {
            $s = $this->stats()[$cell] ?? [];
            $demand = (int) ($s['demand'] ?? 0);
            $supply = (int) ($s['supply'] ?? 0);
        }

        return min(max($this->computed($demand, $supply), $over), (float) config('pricing.max_surge', 3.0));
    }

    /** Hexes near a point, for the captain overlay. Only cells with surge unless $all. */
    public function overlay(float $lat, float $lng, int $rings, bool $all = false): array
    {
        $near = array_flip($this->grid->disk($this->grid->cell($lat, $lng), $rings));
        $out = [];
        foreach ($this->multipliers() as $cell => $info) {
            if (! isset($near[$cell]) || (! $all && $info['multiplier'] <= 1.0)) {
                continue;
            }
            $out[] = ['cell' => $cell, 'multiplier' => $info['multiplier'], 'boundary' => $this->grid->boundary($cell)];
        }

        return $out;
    }
}
