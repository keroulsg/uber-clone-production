<?php

namespace Tests\Feature;

use App\Models\HexSurgeOverride;
use App\Models\IntercityRoute;
use App\Models\Ride;
use App\Models\RideDriverOffer;
use App\Models\ServiceArea;
use App\Models\Setting;
use App\Models\User;
use App\Models\VehicleType;
use App\Services\Hex\HexGrid;
use App\Services\RideService;
use Database\Seeders\ServiceAreaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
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

    public function test_routes_list_prices_from_the_formula_not_the_stored_price(): void
    {
        $this->route->replicate()->fill(['destination_name' => 'Hidden', 'is_active' => false])->save();
        $rows = $this->actAsRider()->getJson('/api/v1/intercity/routes')->assertOk()->json('data');
        $this->assertCount(1, $rows);
        $this->assertNotEquals(650.0, $rows[0]['price']);
        $this->assertEquals('formula', $rows[0]['price_source']);
        $this->assertFalse($rows[0]['price_is_fixed']);
        $this->assertEquals(650.0, $rows[0]['stored_price']);
        $this->assertEquals('route_table', $rows[0]['route_provider']);
        $this->assertEquals('Alexandria', $rows[0]['destination']['name']);
    }

    public function test_the_switch_brings_the_stored_price_back_and_keeps_the_route_data(): void
    {
        Setting::updateOrCreate(['key' => 'intercity_pricing'], ['value' => 'route']);

        $rows = $this->actAsRider()->getJson('/api/v1/intercity/routes')->assertOk()->json('data');
        $this->assertEquals(650.0, $rows[0]['price']);
        $this->assertTrue($rows[0]['price_is_fixed']);
        $this->assertEquals(650.0, (float) IntercityRoute::find($this->route->id)->price);
    }

    public function test_intercity_prices_follow_demand_and_the_admin_cap(): void
    {
        HexSurgeOverride::create([
            'cell' => app(HexGrid::class)->cell(30.0600, 31.2400),
            'multiplier' => 2.0,
            'is_active' => true,
            'expires_at' => now()->addHour(),
        ]);

        $quote = $this->actAsRider()->postJson('/api/v1/intercity/estimate', [
            'intercity_route_id' => $this->route->id, 'pickup_latitude' => 30.06, 'pickup_longitude' => 31.24,
        ])->assertOk()->json('data');
        $this->assertEqualsWithDelta(2.0, (float) $quote['surge_multiplier'], 0.001);

        // The admin cap wins over a demand spike.
        Setting::updateOrCreate(['key' => 'surge_max_multiplier'], ['value' => '1.5']);

        $capped = $this->actAsRider()->postJson('/api/v1/intercity/estimate', [
            'intercity_route_id' => $this->route->id, 'pickup_latitude' => 30.06, 'pickup_longitude' => 31.24,
        ])->assertOk()->json('data');
        $this->assertEqualsWithDelta(1.5, (float) $capped['surge_multiplier'], 0.001);
        $this->assertLessThan((float) $quote['fare'], (float) $capped['fare']);
    }

    public function test_an_intercity_booking_carries_the_demand_multiplier(): void
    {
        HexSurgeOverride::create([
            'cell' => app(HexGrid::class)->cell(30.0600, 31.2400),
            'multiplier' => 2.0,
            'is_active' => true,
            'expires_at' => now()->addHour(),
        ]);
        $this->driver->update(['accepts_intercity' => true]);

        $this->actAsRider()->postJson('/api/v1/rides', $this->body())->assertStatus(201);

        $ride = Ride::latest('id')->first();
        $this->assertEqualsWithDelta(2.0, (float) $ride->surge_multiplier, 0.001);
        $this->assertEqualsWithDelta(2.0, (float) $ride->pricing_snapshot['surge_multiplier'], 0.001);
    }

    public function test_intercity_booking_uses_the_route_price_and_destination_not_the_client(): void
    {
        $this->driver->update(['accepts_intercity' => true]);
        $this->actAsRider()->postJson('/api/v1/rides', $this->body([
            'agreed_fare' => 1, 'estimated_fare' => 1, 'destination_latitude' => 30.0, 'destination_longitude' => 31.0,
        ]))->assertStatus(201)->assertJsonPath('data.tripType', 'intercity')->assertJsonPath('data.fareMode', 'fixed');

        $ride = Ride::first();
        $quote = $this->actAsRider()->postJson('/api/v1/intercity/estimate', ['intercity_route_id' => $this->route->id, 'pickup_latitude' => 30.06, 'pickup_longitude' => 31.24])->assertOk()->json('data');
        $this->assertEquals($quote['fare'], (float) $ride->agreed_fare);
        $this->assertEquals('formula', $ride->pricing_snapshot['price_source']);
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

        $this->assertEquals((float) $ride->agreed_fare, (float) $ride->fresh()->actual_fare);
    }

    public function test_estimate_uses_osrm_distance_and_flags_provider(): void
    {
        config(['routing.driver' => 'osrm', 'routing.osrm.base_url' => 'http://osrm.test']);
        Http::fake(['osrm.test/*' => Http::response(['code' => 'Ok', 'routes' => [['distance' => 460350, 'duration' => 20000]]])]);
        $d = $this->actAsRider()->postJson('/api/v1/intercity/estimate', [
            'pickup_latitude' => 30.0444, 'pickup_longitude' => 31.2357, 'destination_latitude' => 27.2579, 'destination_longitude' => 33.8116,
            'vehicle_type_id' => $this->vehicleType->id,
        ])->assertOk()->assertJsonPath('data.route_provider', 'osrm')->json('data');
        $this->assertEquals(460.4, $d['distance_km']);
        $this->assertGreaterThan(3000, $d['fare']);
        $this->assertFalse($d['approximate']);
    }

    public function test_booking_by_coordinates_without_a_route_row(): void
    {
        $this->actAsRider()->postJson('/api/v1/rides', [
            'trip_type' => 'intercity', 'pickup_latitude' => 30.06, 'pickup_longitude' => 31.24, 'pickup_address' => 'Zamalek',
            'destination_latitude' => 27.2579, 'destination_longitude' => 33.8116, 'destination_address' => 'Hurghada',
            'vehicle_type_id' => $this->vehicleType->id, 'payment_method' => 'cash',
        ])->assertStatus(201);
        $ride = Ride::first();
        $this->assertNull($ride->intercity_route_id);
        $this->assertGreaterThan(300, (float) $ride->estimated_distance);
        $this->assertGreaterThan(2000, (float) $ride->agreed_fare);
    }

    public function test_estimate_refuses_short_and_non_egypt_destinations(): void
    {
        $base = ['pickup_latitude' => 30.06, 'pickup_longitude' => 31.24, 'vehicle_type_id' => $this->vehicleType->id];
        $this->actAsRider()->postJson('/api/v1/intercity/estimate', $base + ['destination_latitude' => 30.0131, 'destination_longitude' => 31.2089])
            ->assertStatus(422)->assertJsonPath('error_code', 'TRIP_TOO_SHORT_FOR_INTERCITY');
        $this->actAsRider()->postJson('/api/v1/intercity/estimate', $base + ['destination_latitude' => 48.85, 'destination_longitude' => 2.35])
            ->assertStatus(422)->assertJsonPath('error_code', 'DESTINATION_OUTSIDE_EGYPT');
    }

    public function test_destinations_catalog(): void
    {
        $rows = $this->actAsRider()->getJson('/api/v1/intercity/destinations?lat=30.06&lng=31.24')->assertOk()->json('data');
        $this->assertGreaterThan(30, count($rows));
        $hur = collect($rows)->firstWhere('key', 'hurghada');
        $this->assertEquals('الغردقة', $hur['name_ar']);
        $this->assertGreaterThan(300, $hur['approx_road_km']);
        $this->actAsRider()->getJson('/api/v1/intercity/destinations?q=luxor')->assertOk()->assertJsonCount(1, 'data');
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
