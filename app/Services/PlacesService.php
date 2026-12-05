<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Address search and reverse geocoding through a Photon-compatible server (no paid key). */
class PlacesService
{
    /**
     * @param  string|null  $bbox  min_lon,min_lat,max_lon,max_lat. Null uses the city box from config.
     * @return array{0: array<int, array<string, mixed>>, 1: bool} results and whether the provider failed
     */
    public function search(string $q, ?float $lat, ?float $lng, int $limit, ?string $bbox = null): array
    {
        $q = trim(preg_replace('/\s+/u', ' ', $q));
        // Round the bias point so nearby riders share cache entries
        $biasLat = $lat !== null ? round($lat, 2) : null;
        $biasLng = $lng !== null ? round($lng, 2) : null;
        $key = 'places:s:'.md5(mb_strtolower($q).'|'.$biasLat.'|'.$biasLng.'|'.$limit.'|'.($bbox ?? 'city'));
        if (($hit = Cache::get($key)) !== null) {
            return [$hit, false];
        }

        try {
            $res = Http::withUserAgent(config('places.user_agent'))->timeout(config('places.timeout'))->acceptJson()
                ->get(rtrim(config('places.base_url'), '/').'/api/', array_filter([
                    'q' => $q, 'limit' => $limit, 'lang' => 'default', 'bbox' => $bbox ?? config('places.bbox'),
                    'lat' => $biasLat, 'lon' => $biasLng,
                ], fn ($v) => $v !== null));
            if (! $res->ok()) {
                throw new \RuntimeException('Places provider returned '.$res->status());
            }
            $items = collect($res->json('features', []))->map(fn ($f) => $this->format($f))->filter()->values()->all();
        } catch (Throwable $e) {
            Log::warning('Places search failed: '.$e->getMessage());

            return [[], true];
        }
        Cache::put($key, $items, config('places.search_cache_seconds'));

        return [$items, false];
    }

    /** @return array<string, mixed>|null */
    public function reverse(float $lat, float $lng): ?array
    {
        $key = 'places:r:'.round($lat, 4).':'.round($lng, 4);
        if (($hit = Cache::get($key)) !== null) {
            return $hit ?: null;
        }
        try {
            $res = Http::withUserAgent(config('places.user_agent'))->timeout(config('places.timeout'))->acceptJson()
                ->get(rtrim(config('places.base_url'), '/').'/reverse', ['lat' => $lat, 'lon' => $lng, 'lang' => 'default']);
            if (! $res->ok()) {
                throw new \RuntimeException('Places provider returned '.$res->status());
            }
            $item = $this->format($res->json('features.0'));
        } catch (Throwable $e) {
            Log::warning('Places reverse failed: '.$e->getMessage());

            return null;
        }
        Cache::put($key, $item ?: [], config('places.reverse_cache_seconds'));

        return $item;
    }

    /** @return array<string, mixed>|null */
    private function format(?array $f): ?array
    {
        $c = $f['geometry']['coordinates'] ?? null;
        if (! $c || count($c) < 2) {
            return null;
        }
        $p = $f['properties'] ?? [];
        $street = trim(($p['street'] ?? '').' '.($p['housenumber'] ?? ''));
        $name = $p['name'] ?? ($street ?: ($p['district'] ?? $p['city'] ?? ''));
        if ($name === '') {
            return null;
        }
        $parts = array_values(array_unique(array_filter([
            ($p['name'] ?? null) ? $street : null, $p['locality'] ?? null, $p['district'] ?? null, $p['city'] ?? null, $p['state'] ?? null,
        ], fn ($v) => $v !== null && $v !== '' && $v !== $name)));

        return [
            'id' => ($p['osm_type'] ?? '').($p['osm_id'] ?? ''),
            'name' => $name,
            'address' => implode('، ', $parts),
            // One readable line for the pickup field: name plus the two nearest areas, never coordinates
            'label' => implode('، ', array_slice(array_merge([$name], $parts), 0, 3)),
            'lat' => (float) $c[1],
            'lng' => (float) $c[0],
            'type' => $p['osm_value'] ?? ($p['type'] ?? null),
            'source' => 'search',
        ];
    }
}
