<?php

namespace Tests\Feature;

use App\Enums\RideStatus;
use App\Http\Resources\RideResource;
use App\Models\Driver;
use App\Models\Ride;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\ChildRideService;
use App\Services\RideService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;
use Tests\Concerns\MakesRideActors;
use Tests\TestCase;

/** A mother sends her child on a ride alone: female captain unless she agrees otherwise, handover codes, stops she must allow. */
class ChildRideTest extends TestCase
{
    use MakesRideActors, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'sync', 'women_mode.enabled' => true, 'women_mode.child_rides_enabled' => true]);
        $this->makeActors();
        $this->driver->update(['gender' => 'male']);
    }

    private function childRide(array $attrs = []): Ride
    {
        $ride = Ride::factory()->create(array_merge([
            'rider_id' => $this->riderUser->id,
            'vehicle_type_id' => $this->vehicleType->id,
            'status' => RideStatus::SearchingDriver,
            'pickup_latitude' => 30.0600,
            'pickup_longitude' => 31.2400,
            'women_mode' => true,
            'gender_match_state' => 'searching_female',
            'unaccompanied_child' => true,
            'child_passenger_name' => 'Yassin',
            'child_passenger_age' => 8,
        ], $attrs));

        return app(ChildRideService::class)->prepare($ride);
    }

    private function femaleCaptain(): Driver
    {
        $user = User::factory()->create();
        $driver = Driver::factory()->create([
            'user_id' => $user->id,
            'gender' => 'female',
            'female_only' => true,
            'women_mode_approved_at' => now(),
            'latitude' => 30.0700,
            'longitude' => 31.2400,
            'is_online' => true,
            'status' => 'approved',
            'is_approved' => true,
            'is_verified' => true,
            'is_active' => true,
        ]);
        Vehicle::factory()->create([
            'driver_id' => $driver->id,
            'vehicle_type_id' => $this->vehicleType->id,
            'is_active' => true,
            'status' => 'active',
        ]);

        return $driver;
    }

    public function test_a_child_ride_is_created_with_two_handover_codes_and_a_live_link(): void
    {
        $ride = $this->childRide();

        $this->assertMatchesRegularExpression('/^\d{4}$/', (string) $ride->pickup_code);
        $this->assertMatchesRegularExpression('/^\d{4}$/', (string) $ride->dropoff_code);
        $this->assertNotSame($ride->pickup_code, $ride->dropoff_code);
        $this->assertDatabaseHas('notifications', ['type' => 'child_ride_booked', 'notifiable_id' => $this->riderUser->id]);
        $this->assertDatabaseHas('trip_shares', ['ride_id' => $ride->id, 'user_id' => $this->riderUser->id]);
    }

    public function test_a_child_ride_goes_to_a_female_captain_only(): void
    {
        Queue::fake();
        $female = $this->femaleCaptain();
        $ride = $this->childRide();

        $offer = app(RideService::class)->dispatchRide($ride);

        $this->assertNotNull($offer);
        $this->assertSame($female->id, $offer->driver_id);
    }

    public function test_the_captain_cannot_start_before_the_pickup_code(): void
    {
        $ride = $this->childRide([
            'status' => RideStatus::DriverArrived,
            'driver_id' => $this->driver->id,
            'gender_match_state' => 'matched_male_consented',
            'male_captain_consent' => true,
        ]);

        try {
            app(RideService::class)->startRide($ride->id);
            $this->fail('The trip started without the pickup code');
        } catch (\RuntimeException $e) {
            $this->assertSame(422, $e->getCode());
        }

        $this->assertSame(RideStatus::DriverArrived, $ride->fresh()->status);
    }

    public function test_the_wrong_pickup_code_is_refused_and_the_right_one_lets_the_trip_start(): void
    {
        $ride = $this->childRide([
            'status' => RideStatus::DriverArrived,
            'driver_id' => $this->driver->id,
            'male_captain_consent' => true,
        ]);

        $this->actingAs($this->driverUser)
            ->postJson("/api/v1/driver/rides/{$ride->id}/pickup-code", ['code' => '0000'])
            ->assertStatus(422);

        $this->assertNull($ride->fresh()->pickup_code_verified_at);

        $this->actingAs($this->driverUser)
            ->postJson("/api/v1/driver/rides/{$ride->id}/pickup-code", ['code' => $ride->pickup_code])
            ->assertOk();

        $this->assertNotNull($ride->fresh()->pickup_code_verified_at);
        $this->assertDatabaseHas('notifications', ['type' => 'child_ride_pickup_confirmed', 'notifiable_id' => $this->riderUser->id]);

        $started = app(RideService::class)->startRide($ride->id);
        $this->assertSame(RideStatus::RideStarted, $started->status);
    }

    public function test_the_trip_cannot_be_completed_before_the_dropoff_code(): void
    {
        $ride = $this->childRide([
            'status' => RideStatus::RideStarted,
            'driver_id' => $this->driver->id,
            'pickup_code_verified_at' => now(),
        ]);

        try {
            app(RideService::class)->completeRide($ride->id, 5.0, 15);
            $this->fail('The trip completed without the drop-off code');
        } catch (\RuntimeException $e) {
            $this->assertSame(422, $e->getCode());
        }
    }

    public function test_the_dropoff_code_is_accepted_from_the_captain(): void
    {
        $ride = $this->childRide([
            'status' => RideStatus::RideStarted,
            'driver_id' => $this->driver->id,
            'pickup_code_verified_at' => now(),
        ]);

        $this->actingAs($this->driverUser)
            ->postJson("/api/v1/driver/rides/{$ride->id}/dropoff-code", ['code' => $ride->dropoff_code])
            ->assertOk();

        $this->assertNotNull($ride->fresh()->dropoff_code_verified_at);
        $this->assertDatabaseHas('notifications', ['type' => 'child_ride_dropoff_confirmed', 'notifiable_id' => $this->riderUser->id]);
    }

    public function test_a_captain_asks_before_stopping_and_the_guardian_answers(): void
    {
        $ride = $this->childRide([
            'status' => RideStatus::RideStarted,
            'driver_id' => $this->driver->id,
            'pickup_code_verified_at' => now(),
        ]);

        $this->actingAs($this->driverUser)
            ->postJson("/api/v1/driver/rides/{$ride->id}/request-stop", ['reason' => 'Petrol station'])
            ->assertOk();

        $this->assertSame('pending', $ride->fresh()->stop_request_state);
        $this->assertDatabaseHas('notifications', ['type' => 'child_ride_stop_requested', 'notifiable_id' => $this->riderUser->id]);

        $this->actingAs($this->riderUser)
            ->postJson("/api/v1/rides/{$ride->id}/stop-decision", ['approve' => true])
            ->assertOk();

        $this->assertSame('approved', $ride->fresh()->stop_request_state);
        $this->assertDatabaseHas('notifications', ['type' => 'child_ride_stop_approved', 'notifiable_id' => $this->driverUser->id]);
    }

    public function test_the_guardian_can_refuse_a_stop(): void
    {
        $ride = $this->childRide([
            'status' => RideStatus::RideStarted,
            'driver_id' => $this->driver->id,
            'pickup_code_verified_at' => now(),
        ]);

        app(ChildRideService::class)->requestStop($ride, 'Pick up a friend');

        $this->actingAs($this->riderUser)
            ->postJson("/api/v1/rides/{$ride->id}/stop-decision", ['approve' => false])
            ->assertOk();

        $this->assertSame('declined', $ride->fresh()->stop_request_state);
        $this->assertDatabaseHas('notifications', ['type' => 'child_ride_stop_declined', 'notifiable_id' => $this->driverUser->id]);
    }

    public function test_a_stop_cannot_be_asked_for_before_the_trip_starts(): void
    {
        $ride = $this->childRide(['driver_id' => $this->driver->id]);

        $this->actingAs($this->driverUser)
            ->postJson("/api/v1/driver/rides/{$ride->id}/request-stop", ['reason' => 'Petrol station'])
            ->assertStatus(422);
    }

    public function test_the_handover_codes_are_shown_to_the_guardian_and_never_to_the_captain(): void
    {
        $ride = $this->childRide([
            'status' => RideStatus::DriverArrived,
            'driver_id' => $this->driver->id,
        ]);

        $this->actingAs($this->riderUser)
            ->getJson("/api/v1/rides/{$ride->id}")
            ->assertOk()
            ->assertJsonPath('data.childRide.pickupCode', $ride->pickup_code)
            ->assertJsonPath('data.childRide.dropoffCode', $ride->dropoff_code)
            ->assertJsonPath('data.childRide.handover.pickupConfirmed', false)
            ->assertJsonPath('data.childRide.unaccompanied', true);

        // The captain's own view of the same ride never carries the codes
        $captainView = (new RideResource($ride->load('driver.user')))->toArray(
            Request::create('/x', 'GET')->setUserResolver(fn () => $this->driverUser)
        );
        $this->assertNull($captainView['childRide']['pickupCode']);
        $this->assertNull($captainView['childRide']['dropoffCode']);
        $this->assertTrue($captainView['childRide']['handover']['pickupRequired']);
    }

    public function test_booking_a_child_ride_forces_womens_mode_and_saves_the_child(): void
    {
        $this->actingAs($this->riderUser)
            ->postJson('/api/v1/rides', [
                'pickup_latitude' => 30.0600,
                'pickup_longitude' => 31.2400,
                'pickup_address' => 'Dokki, Giza',
                'destination_latitude' => 30.0444,
                'destination_longitude' => 31.2357,
                'destination_address' => 'School, Mohandessin',
                'vehicle_type_id' => $this->vehicleType->id,
                'unaccompanied_child' => true,
                'child_passenger_name' => 'Yassin',
                'child_passenger_age' => 8,
            ])
            ->assertCreated();

        $ride = Ride::where('rider_id', $this->riderUser->id)->latest('id')->first();
        $this->assertTrue((bool) $ride->unaccompanied_child);
        $this->assertTrue((bool) $ride->women_mode);
        $this->assertSame('searching_female', $ride->gender_match_state);
        $this->assertSame('Yassin', $ride->child_passenger_name);
        $this->assertNotNull($ride->pickup_code);
        $this->assertNotNull($ride->dropoff_code);
    }

    public function test_a_child_below_the_minimum_age_is_refused(): void
    {
        $this->actingAs($this->riderUser)
            ->postJson('/api/v1/rides', [
                'pickup_latitude' => 30.0600,
                'pickup_longitude' => 31.2400,
                'pickup_address' => 'Dokki, Giza',
                'destination_latitude' => 30.0444,
                'destination_longitude' => 31.2357,
                'destination_address' => 'School, Mohandessin',
                'vehicle_type_id' => $this->vehicleType->id,
                'unaccompanied_child' => true,
                'child_passenger_age' => 3,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'CHILD_AGE_OUT_OF_RANGE');
    }

    public function test_admin_can_see_child_rides_and_their_handover_state(): void
    {
        $ride = $this->childRide([
            'status' => RideStatus::RideStarted,
            'driver_id' => $this->driver->id,
            'pickup_code_verified_at' => now(),
        ]);

        $admin = User::factory()->create(['is_active' => true]);
        $admin->roles()->attach(Role::findOrCreate('admin')->id);

        $this->actingAs($admin)
            ->getJson('/api/v1/admin/child-rides')
            ->assertOk()
            ->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.rides.0.id', (string) $ride->id)
            ->assertJsonPath('data.rides.0.passenger', 'Yassin')
            ->assertJsonPath('data.rides.0.pickup_confirmed', true)
            ->assertJsonPath('data.rides.0.dropoff_confirmed', false);

        $this->actingAs($admin)
            ->getJson('/api/v1/admin/women-mode/stats')
            ->assertOk()
            ->assertJsonPath('data.unaccompanied_rides', 1);
    }

    public function test_a_captain_cannot_touch_another_captains_child_ride(): void
    {
        $ride = $this->childRide(['driver_id' => $this->femaleCaptain()->id]);

        $this->actingAs($this->driverUser)
            ->postJson("/api/v1/driver/rides/{$ride->id}/pickup-code", ['code' => '1234'])
            ->assertStatus(403);
    }

    private function bookingPayload(array $extra = []): array
    {
        return array_merge([
            'pickup_latitude' => 30.0600,
            'pickup_longitude' => 31.2400,
            'pickup_address' => 'Dokki, Giza',
            'destination_latitude' => 30.0444,
            'destination_longitude' => 31.2357,
            'destination_address' => 'Tahrir, Cairo',
            'vehicle_type_id' => $this->vehicleType->id,
            'unaccompanied_child' => true,
            'child_passenger_name' => 'Yassin',
            'child_passenger_age' => 8,
        ], $extra);
    }

    public function test_a_child_ride_cannot_be_booked_while_the_switch_is_off(): void
    {
        config(['women_mode.child_rides_enabled' => false]);

        $this->actingAs($this->riderUser)
            ->postJson('/api/v1/rides', $this->bookingPayload())
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'CHILD_RIDES_DISABLED');

        $this->assertDatabaseCount('rides', 0);
    }

    public function test_the_admin_switch_opens_child_rides(): void
    {
        config(['women_mode.child_rides_enabled' => false]);
        $admin = User::factory()->create(['is_active' => true]);
        $admin->roles()->attach(Role::findOrCreate('admin')->id);

        $this->actingAs($admin)
            ->getJson('/api/v1/admin/switches')
            ->assertOk()
            ->assertJsonPath('data.child_rides_enabled', false);

        $this->actingAs($admin)
            ->postJson('/api/v1/admin/switches', ['child_rides_enabled' => true])
            ->assertOk()
            ->assertJsonPath('data.child_rides_enabled', true);

        $this->actingAs($this->riderUser)
            ->postJson('/api/v1/rides', $this->bookingPayload())
            ->assertStatus(201)
            ->assertJsonPath('data.childRide.unaccompanied', true);

        $this->assertDatabaseHas('rides', ['unaccompanied_child' => true, 'women_mode' => true]);
    }

    public function test_the_guardian_is_never_asked_to_allow_a_male_captain(): void
    {
        Queue::fake();
        $ride = $this->childRide(['created_at' => now()->subMinutes(10)]);

        // The only captain around is male, so women's mode would have asked her by now.
        app(RideService::class)->dispatchRide($ride);

        $ride->refresh();
        $this->assertNull($ride->consent_requested_at);
        $this->assertNotSame('awaiting_consent', $ride->gender_match_state);
        $this->assertDatabaseMissing('notifications', [
            'type' => 'gender_consent_needed',
            'notifiable_id' => $this->riderUser->id,
        ]);
    }

    public function test_a_male_captain_cannot_take_a_child_ride_even_if_she_agreed(): void
    {
        $ride = $this->childRide(['male_captain_consent' => true]);

        try {
            app(RideService::class)->acceptRide($ride, $this->driver->id);
            $this->fail('A male captain took a child ride');
        } catch (\RuntimeException $e) {
            $this->assertSame(403, $e->getCode());
        }

        $this->assertNull($ride->fresh()->driver_id);
    }

    public function test_the_public_app_config_carries_the_child_ride_flag(): void
    {
        config(['women_mode.child_rides_enabled' => false]);

        $this->getJson('/api/v1/config')
            ->assertOk()
            ->assertJsonPath('data.features.child_rides', false);

        $admin = User::factory()->create(['is_active' => true]);
        $admin->roles()->attach(Role::findOrCreate('admin')->id);
        $this->actingAs($admin)
            ->postJson('/api/v1/admin/switches', ['child_rides_enabled' => true])
            ->assertOk();

        $this->getJson('/api/v1/config')
            ->assertOk()
            ->assertJsonPath('data.features.child_rides', true);
    }
}
