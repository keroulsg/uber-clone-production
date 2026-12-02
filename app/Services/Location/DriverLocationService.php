<?php

namespace App\Services\Location;

use App\Events\DriverLocationUpdated;
use App\Models\Driver;
use App\Models\Ride;
use App\Support\Realtime;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;

/**
 * Driver positions. In Redis mode a ping touches only Redis (GEOADD plus a short-lived
 * key); the database copy is written once a minute. Nearby search uses GEOSEARCH, so
 * dispatch does not scan driver rows.
 */
class DriverLocationService
{
    private const GEO_KEY = 'drivers:geo';

    public function usesRedis(): bool
    {
        return config('location.store') === 'redis';
    }

    private function redis()
    {
        return Redis::connection(config('location.redis_connection', 'default'));
    }

    public function update(Driver $driver, float $lat, float $lng, ?float $heading = null): void
    {
        if ($this->usesRedis()) {
            $r = $this->redis();
            $r->geoadd(self::GEO_KEY, $lng, $lat, (string) $driver->id);
            $r->setex($this->posKey($driver->id), (int) config('location.ttl_seconds', 120), json_encode([
                'lat' => $lat, 'lng' => $lng, 'heading' => $heading, 'ts' => now()->timestamp,
            ]));

            if (Cache::add("driver:{$driver->id}:db-write", 1, (int) config('location.db_write_interval_seconds', 60))) {
                Driver::where('id', $driver->id)->update(['latitude' => $lat, 'longitude' => $lng]);
            }
        } else {
            Driver::where('id', $driver->id)->update(['latitude' => $lat, 'longitude' => $lng]);
        }

        $this->broadcastIfOnTrip($driver, $lat, $lng, $heading);
    }

    public function forget(int $driverId): void
    {
        if ($this->usesRedis()) {
            $r = $this->redis();
            $r->zrem(self::GEO_KEY, (string) $driverId);
            $r->del($this->posKey($driverId));
        }
    }

    /** @return array{lat: float, lng: float, heading: ?float}|null */
    public function position(int $driverId): ?array
    {
        if ($this->usesRedis()) {
            $raw = $this->redis()->get($this->posKey($driverId));
            if ($raw) {
                $p = json_decode($raw, true);

                return ['lat' => (float) $p['lat'], 'lng' => (float) $p['lng'], 'heading' => $p['heading'] ?? null];
            }

            return null;
        }

        $d = Driver::find($driverId);

        return $d && $d->latitude !== null
            ? ['lat' => (float) $d->latitude, 'lng' => (float) $d->longitude, 'heading' => null]
            : null;
    }

    /**
     * Candidate driver ids near a point, nearest first. Redis mode only; database mode
     * callers use their own bounding-box query.
     *
     * @return array<int, float> driver id => distance km
     */
    public function nearbyIds(float $lat, float $lng, float $radiusKm, int $limit = 100): array
    {
        $rows = $this->redis()->client()->rawCommand(
            'GEOSEARCH', (string) config('database.redis.options.prefix', '').self::GEO_KEY, // rawCommand bypasses the key prefix
            'FROMLONLAT', $lng, $lat, 'BYRADIUS', $radiusKm, 'km',
            'ASC', 'COUNT', $limit, 'WITHDIST'
        ) ?: [];

        $found = [];
        foreach ($rows as [$id, $dist]) {
            $found[(int) $id] = (float) $dist;
        }
        if (! $found) {
            return [];
        }

        // Drop drivers whose position key expired (app closed, no signal)
        $alive = [];
        foreach ($found as $id => $dist) {
            if ($this->redis()->exists($this->posKey($id))) {
                $alive[$id] = $dist;
            } else {
                $this->redis()->zrem(self::GEO_KEY, (string) $id);
            }
        }

        return $alive;
    }

    private function posKey(int $driverId): string
    {
        return "driver:pos:{$driverId}";
    }

    private function broadcastIfOnTrip(Driver $driver, float $lat, float $lng, ?float $heading): void
    {
        $interval = (int) config('location.broadcast_interval_seconds', 2);
        if (! Cache::add("driver:{$driver->id}:bcast", 1, max(1, $interval))) {
            return;
        }

        $ride = Ride::where('driver_id', $driver->id)
            ->whereIn('status', ['driver_assigned', 'driver_arrived', 'ride_started'])
            ->value('id');

        if ($ride) {
            Realtime::emit(new DriverLocationUpdated($driver, $lat, $lng, $heading, (int) $ride));
        }
    }
}
