<?php

namespace Tests\Feature;

use App\Enums\RideStatus;
use App\Events\DriverLocationUpdated;
use App\Models\Ride;
use App\Repositories\DriverRepository;
use App\Services\Location\DriverLocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Tests\Concerns\MakesRideActors;
use Tests\TestCase;

class RedisDriverLocationTest extends TestCase
{
    use MakesRideActors, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.redis.default.database' => 15, 'location.store' => 'redis']);
        try {
            Redis::connection('default')->flushdb();
        } catch (\Throwable $e) {
            $this->markTestSkipped('Redis not reachable: '.$e->getMessage());
        }
        $this->makeActors();
    }

    public function test_ping_goes_to_redis_and_database_is_written_only_once_a_minute(): void
    {
        $svc = app(DriverLocationService::class);
        $this->driver->update(['latitude' => null, 'longitude' => null]);

        $svc->update($this->driver, 30.05, 31.24);
        $svc->update($this->driver, 30.06, 31.25);

        $this->assertEquals(30.06, $svc->position($this->driver->id)['lat']);
        // DB only has the first ping
        $this->assertEquals(30.05, (float) $this->driver->fresh()->latitude);
    }

    public function test_nearby_search_is_ordered_by_distance_and_dispatch_uses_it(): void
    {
        $svc = app(DriverLocationService::class);
        $svc->update($this->driver, 30.0700, 31.2400);

        $ids = $svc->nearbyIds(30.06, 31.24, 10);
        $this->assertSame([$this->driver->id], array_keys($ids));

        $eligible = app(DriverRepository::class)->findEligibleForRide(30.06, 31.24, $this->vehicleType->id);
        $this->assertCount(1, $eligible);

        $svc->forget($this->driver->id);
        $this->assertCount(0, app(DriverRepository::class)->findEligibleForRide(30.06, 31.24, $this->vehicleType->id));
    }

    public function test_far_driver_is_not_returned(): void
    {
        app(DriverLocationService::class)->update($this->driver, 31.2, 29.9); // Alexandria
        $this->assertSame([], app(DriverLocationService::class)->nearbyIds(30.06, 31.24, 50));
    }

    public function test_location_broadcast_only_during_a_trip_and_is_throttled(): void
    {
        Event::fake([DriverLocationUpdated::class]);
        $svc = app(DriverLocationService::class);

        $svc->update($this->driver, 30.05, 31.24);
        Event::assertNotDispatched(DriverLocationUpdated::class);

        Cache::flush();
        Ride::factory()->create([
            'rider_id' => $this->riderUser->id, 'driver_id' => $this->driver->id,
            'status' => RideStatus::DriverAssigned,
        ]);
        $svc->update($this->driver, 30.051, 31.241);
        $svc->update($this->driver, 30.052, 31.242); // inside the 2s window
        Event::assertDispatchedTimes(DriverLocationUpdated::class, 1);
    }
}
