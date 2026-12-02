<?php

namespace Tests\Feature;

use App\Models\IntercityRoute;
use App\Models\Ride;
use App\Models\RideDriverOffer;
use App\Models\ServiceArea;
use App\Models\User;
use App\Models\VehicleType;
use App\Services\RideService;
use Database\Seeders\ServiceAreaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\Concerns\MakesRideActors;
use Tests\TestCase;

class IntercityTest extends TestCase
{
    use MakesRideActors, RefreshDatabase;

    private IntercityRoute $route;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->makeActors();
        $this->seed(ServiceAreaSeeder::class);
        $this->route = IntercityRoute::create([
            'origin_area_id' => ServiceArea::where('slug', 'cairo')->value('id'),
            'destination_name' => 'Alexandria', 'destination_governorate' => 'Alexandria',
            'destination_latitude' => 31.2001, 'destination_longitude' => 29.9187,
            'vehicle_type_id' => $this->vehicleType->id, 'distance_km' => 220, 'price' => 650,
        ]);
    }

    private function body(array $over = []): array
    {
        return array_merge([
            'trip_type' => 'intercity', 'intercity_route_id' => $this->route->id,
            'pickup_latitude' => 30.0600, 'pickup_longitude' => 31.2400, 'pickup_address' => 'Zamalek',
            'payment_method' => 'cash',
        ], $over);
    }

    public function test_routes_list_shows_fixed_prices(): void
    {
        $this->route->replicate()->fill(['destination_name' => 'Hidden', 'is_active' => false])->save();
        $rows = $this->actAsRider()->getJson('/api/v1/intercity/routes')->assertOk()->json('data');
        $this->assertCount(1, $rows);
        $this->assertEquals(650.0, $rows[0]['price']);
        $this->assertEquals('Alexandria', $rows[0]['destination']['name']);
    }

    public function test_intercity_booking_uses_the_route_price_and_destination_not_the_client(): void
    {
        $this->driver->update(['accepts_intercity' => true]);
        $this->actAsRider()->postJson('/api/v1/rides', $this->body([
            'agreed_fare' => 1, 'estimated_fare' => 1, 'destination_latitude' => 30.0, 'destination_longitude' => 31.0,
        ]))->assertStatus(201)->assertJsonPath('data.tripType', 'intercity')->assertJsonPath('data.fareMode', 'route');

        $ride = Ride::first();
        $this->assertEquals(650.0, (float) $ride->agreed_fare);
        $this->assertEqualsWithDelta(31.2001, (float) $ride->destination_latitude, 0.0001);
        $this->assertEquals('Alexandria', $ride->destination_address);
        $this->assertEquals($this->driver->id, RideDriverOffer::first()->driver_id);
    }

    public function test_only_drivers_who_opted_in_get_intercity_offers(): void
    {
        $this->actAsRider()->postJson('/api/v1/rides', $this->body())->assertStatus(201);
        $this->assertEquals(0, RideDriverOffer::count());

        $this->actAsDriver()->postJson('/api/v1/driver/intercity', ['enabled' => true])->assertOk()->assertJsonPath('data.accepts_intercity', true);
        app(RideService::class)->dispatchRide(Ride::first());
        $this->assertEquals(1, RideDriverOffer::count());
    }

    public function test_local_rides_ignore_the_intercity_flag(): void
    {
        $this->assertFalse((bool) $this->driver->fresh()->accepts_intercity);
        $this->actAsRider()->postJson('/api/v1/rides', [
            'pickup_latitude' => 30.0600, 'pickup_longitude' => 31.2400, 'pickup_address' => 'Zamalek',
            'destination_latitude' => 30.0131, 'destination_longitude' => 31.2089, 'destination_address' => 'Giza',
            'vehicle_type_id' => $this->vehicleType->id,
        ])->assertStatus(201)->assertJsonPath('data.tripType', 'local');
        $this->assertEquals(1, RideDriverOffer::count());
    }

    public function test_pickup_must_be_in_the_route_origin_area_and_route_must_be_active(): void
    {
        // Alexandria is outside every service area
        $this->actAsRider()->postJson('/api/v1/rides', $this->body(['pickup_latitude' => 31.2001, 'pickup_longitude' => 29.9187]))
            ->assertStatus(422)->assertJsonPath('error_code', 'PICKUP_OUTSIDE_ROUTE_ORIGIN');

        $this->route->update(['is_active' => false]);
        $this->actAsRider()->postJson('/api/v1/rides', $this->body())->assertStatus(422)->assertJsonPath('error_code', 'ROUTE_UNAVAILABLE');
        $this->assertEquals(0, Ride::count());
    }

    public function test_wrong_vehicle_type_for_the_route_is_refused(): void
    {
        $other = VehicleType::factory()->create(['slug' => 'premium']);
        $this->actAsRider()->postJson('/api/v1/rides', $this->body(['vehicle_type_id' => $other->id]))
            ->assertStatus(422)->assertJsonPath('error_code', 'ROUTE_VEHICLE_MISMATCH');
    }

    public function test_intercity_ride_is_charged_the_route_price(): void
    {
        $this->driver->update(['accepts_intercity' => true]);
        $this->actAsRider()->postJson('/api/v1/rides', $this->body())->assertStatus(201);
        $ride = Ride::first();
        $this->actAsDriver()->postJson("/api/v1/driver/rides/{$ride->id}/accept")->assertOk();
        $svc = app(RideService::class);
        $svc->driverArrived($ride->id);
        $svc->startRide($ride->id);
        $svc->completeRide($ride->id, 220.0, 190);

        $this->assertEquals(650.0, (float) $ride->fresh()->actual_fare);
    }

    public function test_admin_manages_routes_and_riders_cannot(): void
    {
        $this->actAsRider()->postJson('/api/v1/admin/intercity-routes', [])->assertStatus(403);

        $admin = User::factory()->create();
        $admin->roles()->attach(Role::findOrCreate('admin')->id);
        Sanctum::actingAs($admin);
        $id = $this->postJson('/api/v1/admin/intercity-routes', [
            'origin_area_id' => $this->route->origin_area_id, 'destination_name' => 'Suez',
            'destination_latitude' => 29.9668, 'destination_longitude' => 32.5498,
            'vehicle_type_id' => $this->vehicleType->id, 'price' => 300,
        ])->assertStatus(201)->json('data.id');
        $this->putJson("/api/v1/admin/intercity-routes/{$id}", ['price' => 320])->assertOk();
        $this->assertEquals(320.0, (float) IntercityRoute::find($id)->price);
        $this->deleteJson("/api/v1/admin/intercity-routes/{$id}")->assertOk();
    }
}
