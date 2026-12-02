<?php

namespace Tests\Feature;

use App\Enums\RideStatus;
use App\Models\Driver;
use App\Models\DriverDebt;
use App\Models\Ride;
use App\Models\RideBid;
use App\Models\RideDriverOffer;
use App\Models\Rider;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\RideService;
use Database\Seeders\ServiceAreaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\MakesRideActors;
use Tests\TestCase;

class NegotiationTest extends TestCase
{
    use MakesRideActors, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->makeActors();
        $this->seed(ServiceAreaSeeder::class);
    }

    private function booking(array $over = []): array
    {
        return array_merge([
            'pickup_latitude' => 30.0600, 'pickup_longitude' => 31.2400, 'pickup_address' => 'Zamalek',
            'destination_latitude' => 30.0131, 'destination_longitude' => 31.2089, 'destination_address' => 'Giza',
            'vehicle_type_id' => $this->vehicleType->id, 'payment_method' => 'cash',
        ], $over);
    }

    private function quote(): float
    {
        return (float) $this->actAsRider()->postJson('/api/v1/rides/estimate-fare', $this->booking())->assertOk()->json('data.fare');
    }

    private function negotiatedRide(?float $offer = null): Ride
    {
        $offer ??= round($this->quote() * 0.9, 2);
        $this->actAsRider()->postJson('/api/v1/rides', $this->booking(['fare_mode' => 'negotiated', 'offered_fare' => $offer]))->assertStatus(201);

        return Ride::latest('id')->first();
    }

    private function secondDriver(): array
    {
        $u = User::factory()->create();
        $d = Driver::factory()->create([
            'user_id' => $u->id, 'latitude' => 30.0610, 'longitude' => 31.2410, 'is_online' => true,
            'is_approved' => true, 'is_verified' => true, 'is_active' => true, 'status' => 'approved',
        ]);
        Vehicle::factory()->create(['driver_id' => $d->id, 'vehicle_type_id' => $this->vehicleType->id, 'vehicle_class' => 'basic', 'is_active' => true, 'status' => 'active']);

        return [$u, $d];
    }

    public function test_estimate_returns_the_allowed_band(): void
    {
        $data = $this->actAsRider()->postJson('/api/v1/rides/estimate-fare', $this->booking())->assertOk()->json('data.negotiation');
        $this->assertEqualsWithDelta($data['suggested'] * 0.6, $data['min'], 0.01);
        $this->assertEqualsWithDelta($data['suggested'] * 2.5, $data['max'], 0.01);
    }

    public function test_negotiated_booking_keeps_the_agreed_fare_empty_until_a_bid_is_picked(): void
    {
        $ride = $this->negotiatedRide();
        $o = (float) $ride->offered_fare;
        $this->assertEquals('negotiated', $ride->fare_mode);
        $this->assertEqualsWithDelta($this->quote() * 0.9, (float) $ride->offered_fare, 0.01);
        $this->assertNull($ride->agreed_fare);
        $this->assertEquals(RideStatus::SearchingDriver, $ride->status);
    }

    public function test_every_nearby_driver_gets_the_request_at_once(): void
    {
        $this->secondDriver();
        $ride = $this->negotiatedRide();
        $o = (float) $ride->offered_fare;
        $this->assertEquals(2, RideDriverOffer::where('ride_id', $ride->id)->where('status', 'pending')->count());
    }

    public function test_offer_outside_the_band_is_refused(): void
    {
        $q = $this->quote();
        foreach ([$q * 0.2, $q * 5] as $bad) {
            $this->actAsRider()->postJson('/api/v1/rides', $this->booking(['fare_mode' => 'negotiated', 'offered_fare' => $bad]))
                ->assertStatus(422)->assertJsonPath('error_code', 'OFFER_OUT_OF_RANGE');
        }
        $this->actAsRider()->postJson('/api/v1/rides', $this->booking(['fare_mode' => 'negotiated']))->assertStatus(422);
        $this->assertEquals(0, Ride::count());
    }

    public function test_fixed_mode_is_unchanged(): void
    {
        $this->actAsRider()->postJson('/api/v1/rides', $this->booking())->assertStatus(201);
        $ride = Ride::latest('id')->first();
        $this->assertEquals('fixed', $ride->fare_mode);
        $this->assertNotNull($ride->agreed_fare);
        $this->assertNull($ride->offered_fare);
    }

    public function test_driver_counters_rider_lists_bids_and_picks_one_at_that_price(): void
    {
        [$u2, $d2] = $this->secondDriver();
        $ride = $this->negotiatedRide();
        $o = (float) $ride->offered_fare;

        $this->actAsDriver()->postJson("/api/v1/driver/rides/{$ride->id}/bid", ['amount' => $o * 1.3])->assertStatus(201)->assertJsonPath('data.kind', 'counter');
        Sanctum::actingAs($u2);
        $this->postJson("/api/v1/driver/rides/{$ride->id}/bid")->assertStatus(201)->assertJsonPath('data.kind', 'accept')->assertJsonPath('data.amount', $o);

        $bids = $this->actAsRider()->getJson("/api/v1/rides/{$ride->id}/bids")->assertOk()->json('data.bids');
        $this->assertCount(2, $bids);
        $this->assertEquals([$o, round($o * 1.3, 2)], array_column($bids, 'amount'));

        $pick = collect($bids)->firstWhere('amount', round($o * 1.3, 2));
        $this->actAsRider()->postJson("/api/v1/rides/{$ride->id}/bids/{$pick['id']}/select")->assertOk();

        $ride->refresh();
        $this->assertEquals(RideStatus::DriverAssigned, $ride->status);
        $this->assertEquals($this->driver->id, $ride->driver_id);
        $this->assertEquals(round($o * 1.3, 2), (float) $ride->agreed_fare);
        $this->assertEquals('rejected', RideBid::where('driver_id', $d2->id)->first()->status);
        $this->assertEquals('rejected', RideDriverOffer::where('ride_id', $ride->id)->where('driver_id', $d2->id)->first()->status);
    }

    public function test_driver_accept_on_a_negotiated_ride_is_only_a_bid(): void
    {
        $ride = $this->negotiatedRide();
        $o = (float) $ride->offered_fare;
        $this->actAsDriver()->postJson("/api/v1/driver/rides/{$ride->id}/accept")->assertStatus(201)->assertJsonPath('data.kind', 'accept');
        $this->assertEquals(RideStatus::SearchingDriver, $ride->fresh()->status);
        $this->assertNull($ride->fresh()->driver_id);
    }

    public function test_bid_limits_and_access(): void
    {
        $ride = $this->negotiatedRide();
        $o = (float) $ride->offered_fare;
        $est = (float) $ride->estimated_fare;

        $this->actAsDriver()->postJson("/api/v1/driver/rides/{$ride->id}/bid", ['amount' => $est * 4])->assertStatus(422);

        [$u3] = $this->secondDriver();
        RideDriverOffer::where('driver_id', '!=', $this->driver->id)->delete();
        Sanctum::actingAs($u3);
        $this->postJson("/api/v1/driver/rides/{$ride->id}/bid", ['amount' => $o * 1.1])->assertStatus(403); // never offered

        // Another rider cannot read or pick bids
        $other = User::factory()->create();
        Rider::factory()->create(['user_id' => $other->id]);
        $this->actAsDriver()->postJson("/api/v1/driver/rides/{$ride->id}/bid", ['amount' => $o * 1.1])->assertStatus(201);
        $bid = RideBid::first();
        Sanctum::actingAs($other);
        $this->getJson("/api/v1/rides/{$ride->id}/bids")->assertStatus(404);
        $this->postJson("/api/v1/rides/{$ride->id}/bids/{$bid->id}/select")->assertStatus(404);
    }

    public function test_bid_on_a_fixed_price_ride_is_refused(): void
    {
        $this->actAsRider()->postJson('/api/v1/rides', $this->booking())->assertStatus(201);
        $ride = Ride::latest('id')->first();
        $this->actAsDriver()->postJson("/api/v1/driver/rides/{$ride->id}/bid", ['amount' => 30])->assertStatus(409);
    }

    public function test_a_picked_bid_cannot_be_used_twice_or_after_the_ride_moved_on(): void
    {
        $ride = $this->negotiatedRide();
        $o = (float) $ride->offered_fare;
        $this->actAsDriver()->postJson("/api/v1/driver/rides/{$ride->id}/bid", ['amount' => $o * 1.2])->assertStatus(201);
        $bid = RideBid::first();
        $this->actAsRider()->postJson("/api/v1/rides/{$ride->id}/bids/{$bid->id}/select")->assertOk();
        $this->actAsRider()->postJson("/api/v1/rides/{$ride->id}/bids/{$bid->id}/select")->assertStatus(409);
    }

    public function test_driver_at_debt_limit_cannot_bid_and_rider_cannot_pick_a_locked_driver(): void
    {
        $ride = $this->negotiatedRide();
        $o = (float) $ride->offered_fare;
        $this->actAsDriver()->postJson("/api/v1/driver/rides/{$ride->id}/bid", ['amount' => $o * 1.2])->assertStatus(201);
        config(['driver.debt_limit' => 50.0]);
        DriverDebt::create(['driver_id' => $this->driver->id, 'type' => 'commission', 'amount' => 60]);

        $bid = RideBid::first();
        $this->actAsRider()->postJson("/api/v1/rides/{$ride->id}/bids/{$bid->id}/select")->assertStatus(409);
        $this->actAsDriver()->postJson("/api/v1/driver/rides/{$ride->id}/bid", ['amount' => $o * 1.2])->assertStatus(403)->assertJsonPath('error_code', 'DEBT_LIMIT_REACHED');
        $this->assertEquals(RideStatus::SearchingDriver, $ride->fresh()->status);
    }

    public function test_completed_negotiated_ride_charges_the_picked_price(): void
    {
        $ride = $this->negotiatedRide();
        $o = (float) $ride->offered_fare;
        $this->actAsDriver()->postJson("/api/v1/driver/rides/{$ride->id}/bid", ['amount' => 52.5])->assertStatus(201);
        $this->actAsRider()->postJson("/api/v1/rides/{$ride->id}/bids/".RideBid::first()->id.'/select')->assertOk();

        $svc = app(RideService::class);
        $svc->driverArrived($ride->id);
        $svc->startRide($ride->id);
        $svc->completeRide($ride->id, 5.0, 10);

        $this->assertEquals(52.5, (float) $ride->fresh()->actual_fare);
    }

    public function test_search_window_end_cancels_the_ride_and_expires_bids(): void
    {
        $ride = $this->negotiatedRide();
        $o = (float) $ride->offered_fare;
        $this->actAsDriver()->postJson("/api/v1/driver/rides/{$ride->id}/bid", ['amount' => $o * 1.2])->assertStatus(201);

        $this->travel(config('dispatch.search_window_seconds') + 5)->seconds();
        app(RideService::class)->dispatchRide($ride);

        $this->assertEquals(RideStatus::Cancelled, $ride->fresh()->status);
        $this->assertEquals('expired', RideBid::first()->status);
    }

    public function test_unanswered_batch_expires_and_the_next_drivers_are_tried_without_repeating_a_bidder(): void
    {
        config(['negotiation.batch_size' => 1]);
        [$u2, $d2] = $this->secondDriver();
        $ride = $this->negotiatedRide();
        $first = RideDriverOffer::where('ride_id', $ride->id)->first();
        $firstUser = Driver::find($first->driver_id)->user;
        Sanctum::actingAs($firstUser);
        $this->postJson("/api/v1/driver/rides/{$ride->id}/bid")->assertStatus(201);

        // The only pending offer was just used for a bid, so the next dispatch moves on to the other driver
        app(RideService::class)->dispatchRide($ride);
        $offers = RideDriverOffer::where('ride_id', $ride->id)->get();
        $this->assertCount(2, $offers);
        $this->assertEquals(['bid', 'pending'], $offers->pluck('status')->all());
        $this->assertNotEquals($first->driver_id, $offers->last()->driver_id);

        // And nobody is offered twice
        app(RideService::class)->dispatchRide($ride);
        $this->assertCount(2, RideDriverOffer::where('ride_id', $ride->id)->get());
    }
}
