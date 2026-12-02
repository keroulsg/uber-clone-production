<?php

namespace Tests\Feature;

use App\Enums\RideStatus;
use App\Jobs\DispatchRide;
use App\Models\Ride;
use App\Services\RideService;
use Database\Seeders\ServiceAreaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\MakesRideActors;
use Tests\TestCase;

class ScheduledRideTest extends TestCase
{
    use MakesRideActors, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['queue.default' => 'redis']); // not sync, so dispatch goes through the (faked) queue
        $this->withoutMiddleware(ThrottleRequests::class);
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

    public function test_scheduled_ride_is_stored_without_searching_for_a_driver(): void
    {
        $at = now()->addHours(3)->toIso8601String();
        $r = $this->actAsRider()->postJson('/api/v1/rides', $this->booking(['scheduled_at' => $at]))->assertStatus(201);
        $r->assertJsonPath('data.status', 'scheduled');
        $this->assertNotNull($r->json('data.scheduledAt'));
        Queue::assertNothingPushed();
        $this->assertDatabaseMissing('ride_driver_offers', ['ride_id' => Ride::first()->id]);
        $this->getJson('/api/v1/rides/current')->assertJsonPath('data', null);
        $this->assertCount(1, $this->getJson('/api/v1/rides/scheduled')->json('data'));
    }

    public function test_time_window_is_enforced(): void
    {
        $this->actAsRider();
        foreach ([now()->addMinutes(5), now()->subHour(), now()->addDays(8)] as $t) {
            $this->postJson('/api/v1/rides', $this->booking(['scheduled_at' => $t->toIso8601String()]))
                ->assertStatus(422)->assertJsonPath('error_code', 'SCHEDULE_OUT_OF_RANGE');
        }
        $this->assertEquals(0, Ride::count());
    }

    public function test_release_command_only_picks_rides_near_pickup_and_only_once(): void
    {
        $this->actAsRider();
        $this->postJson('/api/v1/rides', $this->booking(['scheduled_at' => now()->addHours(5)->toIso8601String()]))->assertStatus(201);
        $this->postJson('/api/v1/rides', $this->booking(['scheduled_at' => now()->addMinutes(20)->toIso8601String()]))->assertStatus(201);
        [$far, $near] = [Ride::orderBy('id')->first(), Ride::orderBy('id', 'desc')->first()];

        $this->artisan('rides:release-scheduled')->assertSuccessful();
        $this->assertEquals(RideStatus::Scheduled, $far->fresh()->status);
        $this->assertEquals(RideStatus::Scheduled, $near->fresh()->status); // 20 min out, lead is 10

        $this->travel(11)->minutes();
        $this->artisan('rides:release-scheduled')->expectsOutput('Released 1 scheduled ride(s).')->assertSuccessful();
        $this->assertEquals(RideStatus::SearchingDriver, $near->fresh()->status);
        $this->assertNotNull($near->fresh()->dispatch_started_at);
        Queue::assertPushed(DispatchRide::class, 1);

        $this->artisan('rides:release-scheduled')->expectsOutput('Released 0 scheduled ride(s).')->assertSuccessful();
        Queue::assertPushed(DispatchRide::class, 1);
        $this->assertEquals(RideStatus::Scheduled, $far->fresh()->status);
    }

    public function test_search_window_counts_from_release_not_from_booking(): void
    {
        $this->actAsRider()->postJson('/api/v1/rides', $this->booking(['scheduled_at' => now()->addHours(2)->toIso8601String()]))->assertStatus(201);
        $ride = Ride::first();
        $this->travel(2)->hours();
        $this->artisan('rides:release-scheduled')->assertSuccessful();
        app(RideService::class)->dispatchRide($ride->fresh());
        // Booked two hours ago but only just released: must not be cancelled as "search expired"
        $this->assertEquals(RideStatus::SearchingDriver, $ride->fresh()->status);
    }

    public function test_rider_can_cancel_a_scheduled_ride_and_it_is_never_released(): void
    {
        $this->actAsRider()->postJson('/api/v1/rides', $this->booking(['scheduled_at' => now()->addMinutes(30)->toIso8601String()]))->assertStatus(201);
        $ride = Ride::first();
        $this->postJson("/api/v1/rides/{$ride->id}/cancel", ['cancellation_reason' => 'changed plans'])->assertOk();
        $this->assertEquals(RideStatus::Cancelled, $ride->fresh()->status);
        $this->travel(1)->hours();
        $this->artisan('rides:release-scheduled')->assertSuccessful();
        $this->assertEquals(RideStatus::Cancelled, $ride->fresh()->status);
        Queue::assertNotPushed(DispatchRide::class);
    }

    public function test_cap_on_open_scheduled_rides(): void
    {
        $this->actAsRider();
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/rides', $this->booking(['scheduled_at' => now()->addHours(2 + $i)->toIso8601String()]))->assertStatus(201);
        }
        $this->postJson('/api/v1/rides', $this->booking(['scheduled_at' => now()->addHours(9)->toIso8601String()]))
            ->assertStatus(422)->assertJsonPath('error_code', 'TOO_MANY_SCHEDULED');
    }

    public function test_driver_profile_exposes_intercity_opt_in(): void
    {
        Sanctum::actingAs($this->driver->user);
        $this->getJson('/api/v1/driver/profile')->assertOk()->assertJsonPath('data.accepts_intercity', false);
        $this->postJson('/api/v1/driver/intercity', ['enabled' => true])->assertOk();
        $this->getJson('/api/v1/driver/profile')->assertJsonPath('data.accepts_intercity', true);
    }
}
