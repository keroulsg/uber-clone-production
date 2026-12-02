<?php

namespace Tests\Feature;

use App\Enums\RideStatus;
use App\Events\RideOfferedToDriver;
use App\Models\Ride;
use App\Models\RideDriverOffer;
use Database\Seeders\ServiceAreaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\MakesRideActors;
use Tests\TestCase;

class AppDataTest extends TestCase
{
    use MakesRideActors, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->makeActors();
        $this->seed(ServiceAreaSeeder::class);
    }

    private function trip(): array
    {
        return ['pickup_latitude' => 30.0620, 'pickup_longitude' => 31.2400, 'destination_latitude' => 30.0131, 'destination_longitude' => 31.2089];
    }

    public function test_estimate_all_gives_fare_and_eta_per_vehicle_type(): void
    {
        $r = $this->actAsRider()->postJson('/api/v1/rides/estimate-all', $this->trip())->assertOk();
        $row = collect($r->json('data.vehicle_types'))->firstWhere('vehicle_type_id', $this->vehicleType->id);
        $this->assertGreaterThan(0, $row['fare']);
        $this->assertEquals(1, $row['nearby_drivers']);
        $this->assertGreaterThanOrEqual(1, $row['eta_min']);
        $this->assertLessThanOrEqual(5, $row['eta_min']); // driver is ~200 m away
        $this->assertArrayHasKey('min', $row['negotiation']);
    }

    public function test_eta_is_null_when_no_driver_and_area_is_enforced(): void
    {
        $this->driver->update(['is_online' => false]);
        $row = $this->actAsRider()->postJson('/api/v1/rides/estimate-all', $this->trip())->json('data.vehicle_types.0');
        $this->assertNull($row['eta_min']);
        $this->assertEquals(0, $row['nearby_drivers']);
        $this->postJson('/api/v1/rides/estimate-all', ['pickup_latitude' => 25.0, 'pickup_longitude' => 55.0] + $this->trip() + [])->assertStatus(422);
    }

    public function test_nearby_drivers_are_anonymous(): void
    {
        $r = $this->actAsRider()->getJson('/api/v1/rides/nearby-drivers?latitude=30.06&longitude=31.24')->assertOk();
        $this->assertCount(1, $r->json('data'));
        $this->assertEquals(['lat', 'lng'], array_keys($r->json('data.0')));
    }

    public function test_offer_payload_has_everything_the_request_card_needs(): void
    {
        $ride = Ride::factory()->create([
            'rider_id' => $this->riderUser->id, 'vehicle_type_id' => $this->vehicleType->id, 'status' => RideStatus::SearchingDriver,
            'pickup_latitude' => 30.0620, 'pickup_longitude' => 31.2400, 'agreed_fare' => 90, 'payment_method' => 'cash',
            'estimated_distance' => 7.5, 'estimated_duration' => 20,
        ]);
        $p = (new RideOfferedToDriver($this->driver->id, $ride, 30))->broadcastWith();
        foreach (['trip_distance_km', 'trip_duration_min', 'pickup_distance_km', 'pickup_eta_min', 'rider', 'expires_at', 'expires_in_seconds', 'fare', 'payment_method'] as $k) {
            $this->assertArrayHasKey($k, $p);
        }
        $this->assertEquals(7.5, $p['trip_distance_km']);
        $this->assertEquals(30, $p['expires_in_seconds']);
        $this->assertNotNull($p['pickup_eta_min']);

        RideDriverOffer::create(['ride_id' => $ride->id, 'driver_id' => $this->driver->id, 'status' => 'pending']);
        Sanctum::actingAs($this->driverUser);
        $r = $this->getJson('/api/v1/driver/rides/pending')->assertOk();
        $this->assertEquals($ride->id, $r->json('offers.0.ride_id'));
        $this->assertLessThanOrEqual(60, $r->json('offers.0.expires_in_seconds'));
    }

    public function test_earnings_has_trip_counts(): void
    {
        Sanctum::actingAs($this->driverUser);
        $this->getJson('/api/v1/driver/earnings')->assertOk()->assertJsonPath('data.todayTrips', 0)->assertJsonPath('data.totalTrips', 0);
    }
}
