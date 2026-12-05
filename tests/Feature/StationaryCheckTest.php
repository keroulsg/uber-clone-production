<?php

namespace Tests\Feature;

use App\Enums\RideStatus;
use App\Models\Driver;
use App\Models\Ride;
use App\Models\User;
use App\Services\RideStationaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Role;
use Tests\Concerns\MakesRideActors;
use Tests\TestCase;

/** A captain standing still on an active ride is asked if he is still with the rider, and the office hears about silence. */
class StationaryCheckTest extends TestCase
{
    use MakesRideActors, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'queue.default' => 'sync',
            'ride_safety.stationary_enabled' => true,
            'ride_safety.stationary_minutes' => 10,
            'ride_safety.answer_minutes' => 2,
            'ride_safety.movement_meters' => 30,
        ]);
        $this->makeActors();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function activeRide(array $attrs = []): Ride
    {
        return Ride::factory()->create(array_merge([
            'rider_id' => $this->riderUser->id,
            'driver_id' => $this->driver->id,
            'vehicle_type_id' => $this->vehicleType->id,
            'status' => RideStatus::RideStarted,
        ], $attrs));
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->roles()->attach(Role::findOrCreate('admin')->id);

        return $admin;
    }

    public function test_standing_still_keeps_the_clock_and_moving_resets_it(): void
    {
        $ride = $this->activeRide();
        $service = app(RideStationaryService::class);

        $service->onFix($this->driver, 30.0600, 31.2400);
        $first = $ride->fresh()->stationary_since;
        $this->assertNotNull($first);

        // Same spot a few minutes later: still standing still.
        Carbon::setTestNow(now()->addMinutes(5));
        $service->onFix($this->driver, 30.0600, 31.2400);
        $this->assertTrue($ride->fresh()->stationary_since->equalTo($first));

        // 200 metres away: he moved, so the clock starts again.
        $service->onFix($this->driver, 30.0618, 31.2400);
        $this->assertTrue($ride->fresh()->stationary_since->greaterThan($first));
    }

    public function test_ten_minutes_without_moving_asks_the_captain(): void
    {
        $ride = $this->activeRide();
        $service = app(RideStationaryService::class);

        $service->onFix($this->driver, 30.0600, 31.2400);
        Carbon::setTestNow(now()->addMinutes(9));
        $service->check($ride->fresh());
        $this->assertNull($ride->fresh()->stationary_prompt_at);

        Carbon::setTestNow(now()->addMinutes(2));
        $service->check($ride->fresh());

        $this->assertNotNull($ride->fresh()->stationary_prompt_at);
        $this->assertDatabaseHas('notifications', [
            'type' => 'stationary_check',
            'notifiable_id' => $this->driverUser->id,
        ]);
    }

    public function test_silence_for_two_minutes_alerts_the_office_and_the_rider(): void
    {
        $admin = $this->admin();
        $ride = $this->activeRide();
        $service = app(RideStationaryService::class);

        $service->onFix($this->driver, 30.0600, 31.2400);
        Carbon::setTestNow(now()->addMinutes(11));
        $service->check($ride->fresh());

        Carbon::setTestNow(now()->addMinutes(3));
        $service->check($ride->fresh());

        $this->assertNotNull($ride->fresh()->stationary_alert_at);
        $this->assertDatabaseHas('notifications', ['type' => 'stationary_alert', 'notifiable_id' => $admin->id]);
        $this->assertDatabaseHas('notifications', ['type' => 'stationary_alert_rider', 'notifiable_id' => $this->riderUser->id]);
    }

    public function test_the_guardian_of_a_child_ride_is_told(): void
    {
        $ride = $this->activeRide(['unaccompanied_child' => true]);
        $service = app(RideStationaryService::class);

        $service->onFix($this->driver, 30.0600, 31.2400);
        Carbon::setTestNow(now()->addMinutes(11));
        $service->check($ride->fresh());
        Carbon::setTestNow(now()->addMinutes(3));
        $service->check($ride->fresh());

        $this->assertDatabaseHas('notifications', [
            'type' => 'stationary_alert_guardian',
            'notifiable_id' => $this->riderUser->id,
        ]);
        $this->assertDatabaseMissing('notifications', [
            'type' => 'stationary_alert_rider',
            'notifiable_id' => $this->riderUser->id,
        ]);
    }

    public function test_the_captain_answering_clears_the_check(): void
    {
        $ride = $this->activeRide();
        $service = app(RideStationaryService::class);

        $service->onFix($this->driver, 30.0600, 31.2400);
        Carbon::setTestNow(now()->addMinutes(11));
        $service->check($ride->fresh());
        $this->assertNotNull($ride->fresh()->stationary_prompt_at);

        $this->actingAs($this->driverUser)
            ->postJson("/api/v1/driver/rides/{$ride->id}/stationary-ack")
            ->assertOk()
            ->assertJsonPath('success', true);

        $ride = $ride->fresh();
        $this->assertNotNull($ride->stationary_ack_at);
        $this->assertNull($ride->stationary_prompt_at);

        // Two minutes later nothing is raised: he answered.
        Carbon::setTestNow(now()->addMinutes(3));
        $service->check($ride);
        $this->assertNull($ride->fresh()->stationary_alert_at);
    }

    public function test_another_captain_cannot_answer_for_him(): void
    {
        $ride = $this->activeRide(['driver_id' => $this->femaleCaptainId()]);

        $this->actingAs($this->driverUser)
            ->postJson("/api/v1/driver/rides/{$ride->id}/stationary-ack")
            ->assertStatus(403);
    }

    public function test_a_finished_ride_is_not_tracked(): void
    {
        $ride = $this->activeRide(['status' => RideStatus::RideCompleted]);

        app(RideStationaryService::class)->onFix($this->driver, 30.0600, 31.2400);

        $this->assertNull($ride->fresh()->stationary_since);
    }

    public function test_the_office_sees_the_alerts(): void
    {
        $admin = $this->admin();
        $ride = $this->activeRide();
        $service = app(RideStationaryService::class);

        $service->onFix($this->driver, 30.0600, 31.2400);
        Carbon::setTestNow(now()->addMinutes(11));
        $service->check($ride->fresh());
        Carbon::setTestNow(now()->addMinutes(3));
        $service->check($ride->fresh());

        $this->actingAs($admin)
            ->getJson('/api/v1/admin/safety-alerts')
            ->assertOk()
            ->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.alerts.0.ride_id', (string) $ride->id)
            ->assertJsonPath('data.alerts.0.child_ride', false);
    }

    public function test_the_scheduled_command_asks_the_captain(): void
    {
        $this->activeRide();
        app(RideStationaryService::class)->onFix($this->driver, 30.0600, 31.2400);
        Carbon::setTestNow(now()->addMinutes(11));

        $this->artisan('rides:check-stationary')->assertSuccessful();

        $this->assertDatabaseHas('notifications', [
            'type' => 'stationary_check',
            'notifiable_id' => $this->driverUser->id,
        ]);
    }

    private function femaleCaptainId(): int
    {
        $user = User::factory()->create();
        $driver = Driver::factory()->create([
            'user_id' => $user->id,
            'gender' => 'female',
            'is_online' => true,
            'status' => 'approved',
            'is_approved' => true,
            'is_verified' => true,
            'is_active' => true,
        ]);

        return (int) $driver->id;
    }
}
