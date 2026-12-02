<?php

namespace Tests\Feature;

use App\Enums\RideStatus;
use App\Models\Ride;
use App\Models\ServiceArea;
use App\Services\Routing\RouteResult;
use App\Services\Routing\RoutingProvider;
use App\Services\Routing\RoutingService;
use App\Services\RideService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\MakesRideActors;
use Tests\TestCase;

class ServerSideFareAndAreaTest extends TestCase
{
    use RefreshDatabase, MakesRideActors;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeActors();
        $this->seed(\Database\Seeders\ServiceAreaSeeder::class);
    }

    private function booking(array $over = []): array
    {
        return array_merge([
            'pickup_latitude' => 30.0600, 'pickup_longitude' => 31.2400, 'pickup_address' => 'Zamalek',
            'destination_latitude' => 30.0131, 'destination_longitude' => 31.2089, 'destination_address' => 'Giza',
            'vehicle_type_id' => $this->vehicleType->id,
            'payment_method' => 'cash',
        ], $over);
    }

    public function test_booking_inside_cairo_and_giza_is_accepted(): void
    {
        $this->actAsRider()->postJson('/api/v1/rides', $this->booking())->assertStatus(201);
    }

    public function test_pickup_or_destination_outside_service_area_is_refused(): void
    {
        // Alexandria
        $this->actAsRider()->postJson('/api/v1/rides', $this->booking(['pickup_latitude' => 31.2001, 'pickup_longitude' => 29.9187]))
            ->assertStatus(422)->assertJsonPath('error_code', 'OUTSIDE_SERVICE_AREA');
        $this->actAsRider()->postJson('/api/v1/rides', $this->booking(['destination_latitude' => 31.2001, 'destination_longitude' => 29.9187]))
            ->assertStatus(422)->assertJsonPath('error_code', 'OUTSIDE_SERVICE_AREA');
        $this->assertEquals(0, Ride::count());
    }

    public function test_client_sent_distance_never_sets_the_fare(): void
    {
        $a = $this->actAsRider()->postJson('/api/v1/rides', $this->booking())->assertStatus(201)->json('data');
        Ride::query()->delete();
        $b = $this->actAsRider()->postJson('/api/v1/rides', $this->booking([
            'distance' => 0.1, 'estimated_fare' => 1, 'agreed_fare' => 1, 'actual_distance' => 0.1,
        ]))->assertStatus(201)->json('data');

        $this->assertEquals($a['estimatedFare'] ?? $a['estimated_fare'] ?? null, $b['estimatedFare'] ?? $b['estimated_fare'] ?? null);
        $ride = Ride::latest('id')->first();
        $this->assertGreaterThan(1, (float) $ride->agreed_fare);
    }

    public function test_completed_ride_charges_the_agreed_fare_not_a_recomputed_one(): void
    {
        $ride = Ride::factory()->create([
            'rider_id' => $this->riderUser->id, 'driver_id' => $this->driver->id,
            'vehicle_type_id' => $this->vehicleType->id, 'vehicle_id' => $this->vehicle->id,
            'status' => RideStatus::RideStarted, 'payment_method' => 'cash',
            'estimated_distance' => 30, 'estimated_duration' => 60, 'agreed_fare' => 77.00,
        ]);

        app(RideService::class)->completeRide($ride->id, 30, 60);

        $this->assertEquals(77.00, (float) $ride->fresh()->actual_fare);
    }

    public function test_routing_falls_back_to_straight_line_when_provider_fails(): void
    {
        config(['routing.driver' => 'osrm']);
        Http::fake(['*' => Http::response('boom', 500)]);

        $r = app(RoutingService::class)->route(30.06, 31.24, 30.0131, 31.2089);

        $this->assertEquals('straight_line', $r->provider);
        $this->assertGreaterThan(5, $r->distanceKm);
    }

    public function test_osrm_result_is_used_when_available(): void
    {
        config(['routing.driver' => 'osrm']);
        Http::fake(['*' => Http::response(['code' => 'Ok', 'routes' => [['distance' => 12345, 'duration' => 1500]]])]);

        $r = app(RoutingService::class)->route(30.07, 31.25, 30.02, 31.21);

        $this->assertEquals('osrm', $r->provider);
        $this->assertEquals(12.35, $r->distanceKm);
        $this->assertEquals(25, $r->durationMin);
    }

    public function test_empty_areas_open_by_default_but_can_be_forced_closed(): void
    {
        ServiceArea::query()->delete();
        $this->actAsRider()->postJson('/api/v1/rides', $this->booking())->assertStatus(201);

        config(['service_area.enforce_when_empty' => true]);
        \App\Services\ServiceAreaService::flush();
        $this->actAsRider()->postJson('/api/v1/rides', $this->booking())->assertStatus(422);
    }
}
