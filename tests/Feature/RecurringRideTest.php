<?php

namespace Tests\Feature;

use App\Enums\RideStatus;
use App\Models\Ride;
use App\Models\Rider;
use App\Models\User;
use Database\Seeders\ServiceAreaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\MakesRideActors;
use Tests\TestCase;

class RecurringRideTest extends TestCase
{
    use MakesRideActors, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->makeActors();
        $this->seed(ServiceAreaSeeder::class);
    }

    private function body(array $o = []): array
    {
        return array_merge([
            'pickup_latitude' => 30.06, 'pickup_longitude' => 31.24, 'pickup_address' => 'Home',
            'destination_latitude' => 30.0131, 'destination_longitude' => 31.2089, 'destination_address' => 'Work',
            'vehicle_type_id' => $this->vehicleType->id, 'frequency' => 'daily', 'time_of_day' => '08:30',
        ], $o);
    }

    public function test_daily_series_creates_scheduled_rides_for_the_window_once(): void
    {
        $this->travelTo(now('Africa/Cairo')->setTime(12, 0));
        $this->actAsRider()->postJson('/api/v1/recurring-rides', $this->body())->assertStatus(201);
        $n = Ride::where('status', RideStatus::Scheduled)->count();
        $this->assertGreaterThanOrEqual(6, $n);
        $this->assertLessThanOrEqual(7, $n);
        $first = Ride::orderBy('scheduled_at')->first();
        $this->assertEquals('08:30', $first->scheduled_at->copy()->setTimezone('Africa/Cairo')->format('H:i'));

        $this->artisan('rides:generate-recurring')->expectsOutput('Created 0 recurring ride(s).')->assertSuccessful();
        $this->assertEquals($n, Ride::count());
        $this->travel(1)->days();
        $this->artisan('rides:generate-recurring')->expectsOutput('Created 1 recurring ride(s).')->assertSuccessful();
    }

    public function test_weekly_series_only_uses_the_chosen_weekdays(): void
    {
        $this->actAsRider()->postJson('/api/v1/recurring-rides', $this->body(['frequency' => 'weekly', 'weekdays' => [0, 3]]))->assertStatus(201);
        $days = Ride::all()->map(fn ($r) => $r->scheduled_at->copy()->setTimezone('Africa/Cairo')->dayOfWeek)->unique()->sort()->values()->all();
        foreach ($days as $d) {
            $this->assertContains($d, [0, 3]);
        }
        $this->assertGreaterThanOrEqual(1, count($days));
    }

    public function test_stopping_a_series_cancels_upcoming_rides_only(): void
    {
        $id = $this->actAsRider()->postJson('/api/v1/recurring-rides', $this->body())->json('data.id');
        $r = Ride::orderBy('scheduled_at')->first();
        $r->update(['status' => RideStatus::SearchingDriver]); // already released: must stay
        $this->deleteJson("/api/v1/recurring-rides/{$id}")->assertOk();
        $this->assertEquals(RideStatus::SearchingDriver, $r->fresh()->status);
        $this->assertEquals(0, Ride::where('status', RideStatus::Scheduled)->count());
        $this->artisan('rides:generate-recurring')->expectsOutput('Created 0 recurring ride(s).')->assertSuccessful();
        $this->assertCount(0, $this->getJson('/api/v1/recurring-rides')->json('data'));
    }

    public function test_validation_and_ownership(): void
    {
        $this->actAsRider();
        $this->postJson('/api/v1/recurring-rides', $this->body(['frequency' => 'weekly']))->assertStatus(422);
        $this->postJson('/api/v1/recurring-rides', $this->body(['time_of_day' => '25:00']))->assertStatus(422);
        $this->postJson('/api/v1/recurring-rides', $this->body(['pickup_latitude' => 25, 'pickup_longitude' => 55]))->assertStatus(422)->assertJsonPath('error_code', 'OUTSIDE_SERVICE_AREA');
        $id = $this->postJson('/api/v1/recurring-rides', $this->body())->json('data.id');
        $other = Rider::factory()->create();
        Sanctum::actingAs(User::find($other->user_id));
        $this->deleteJson("/api/v1/recurring-rides/{$id}")->assertStatus(404);
    }
}
