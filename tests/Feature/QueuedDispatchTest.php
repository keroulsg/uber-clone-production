<?php

namespace Tests\Feature;

use App\Enums\RideStatus;
use App\Jobs\DispatchRide;
use App\Jobs\ExpireRideOffer;
use App\Models\Driver;
use App\Models\DriverDebt;
use App\Models\Ride;
use App\Models\RideDriverOffer;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\RideService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\MakesRideActors;
use Tests\TestCase;

class QueuedDispatchTest extends TestCase
{
    use RefreshDatabase, MakesRideActors;

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'redis']);
        $this->makeActors();
        $this->driver->update(['status' => 'approved', 'is_approved' => true, 'is_active' => true]);
    }

    private function secondDriver(float $lat = 30.0700): Driver
    {
        $u = User::factory()->create();
        $d = Driver::factory()->create([
            'user_id' => $u->id, 'latitude' => $lat, 'longitude' => 31.2400,
            'is_online' => true, 'status' => 'approved', 'is_approved' => true, 'is_active' => true,
        ]);
        Vehicle::factory()->create(['driver_id' => $d->id, 'vehicle_type_id' => $this->vehicleType->id, 'is_active' => true, 'status' => 'active']);

        return $d;
    }

    private function ride(): Ride
    {
        return Ride::factory()->create([
            'rider_id' => $this->riderUser->id, 'vehicle_type_id' => $this->vehicleType->id,
            'status' => RideStatus::SearchingDriver, 'pickup_latitude' => 30.0600, 'pickup_longitude' => 31.2400,
        ]);
    }

    public function test_offer_goes_to_nearest_driver_and_expiry_job_is_queued(): void
    {
        Queue::fake();
        $this->secondDriver(30.0900);
        $ride = $this->ride();

        $offer = app(RideService::class)->dispatchRide($ride);

        $this->assertEquals($this->driver->id, $offer->driver_id);
        Queue::assertPushed(ExpireRideOffer::class, fn ($j) => $j->offerId === $offer->id);
    }

    public function test_expired_offer_redispatches_to_the_next_driver(): void
    {
        Queue::fake();
        $second = $this->secondDriver(30.0900);
        $ride = $this->ride();
        $offer = app(RideService::class)->dispatchRide($ride);

        $this->travel(61)->seconds();
        (new ExpireRideOffer($offer->id))->handle(app(RideService::class));

        $this->assertEquals('expired', $offer->fresh()->status);
        $next = RideDriverOffer::where('ride_id', $ride->id)->where('status', 'pending')->first();
        $this->assertEquals($second->id, $next->driver_id);
    }

    public function test_expiry_job_does_nothing_if_driver_already_accepted(): void
    {
        Queue::fake();
        $ride = $this->ride();
        $offer = app(RideService::class)->dispatchRide($ride);
        $offer->update(['status' => 'accepted']);

        $this->travel(61)->seconds();
        (new ExpireRideOffer($offer->id))->handle(app(RideService::class));

        $this->assertEquals('accepted', $offer->fresh()->status);
        $this->assertEquals(1, RideDriverOffer::where('ride_id', $ride->id)->count());
    }

    public function test_no_driver_retries_then_cancels_after_search_window(): void
    {
        Queue::fake();
        $this->driver->update(['is_online' => false]);
        $ride = $this->ride();

        app(RideService::class)->dispatchRide($ride);
        Queue::assertPushed(DispatchRide::class);
        $this->assertEquals(RideStatus::SearchingDriver, $ride->fresh()->status);

        $this->travel(config('dispatch.search_window_seconds') + 5)->seconds();
        (new DispatchRide($ride->id))->handle(app(RideService::class));

        $fresh = $ride->fresh();
        $this->assertEquals(RideStatus::Cancelled, $fresh->status);
        $this->assertEquals('system', $fresh->cancelled_by);
    }

    public function test_driver_at_debt_limit_gets_no_offers(): void
    {
        Queue::fake();
        config(['driver.debt_limit' => 50.0]);
        DriverDebt::create(['driver_id' => $this->driver->id, 'type' => 'commission', 'amount' => 60]);

        $this->assertNull(app(RideService::class)->dispatchRide($this->ride()));
    }

    public function test_driver_who_rejected_is_not_offered_again(): void
    {
        Queue::fake();
        $second = $this->secondDriver(30.0900);
        $ride = $this->ride();
        $offer = app(RideService::class)->dispatchRide($ride);
        $offer->update(['status' => 'rejected']);

        $next = app(RideService::class)->dispatchRide($ride);

        $this->assertEquals($second->id, $next->driver_id);
    }
}
