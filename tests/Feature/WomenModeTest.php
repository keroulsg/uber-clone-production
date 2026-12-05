<?php

namespace Tests\Feature;

use App\Enums\RideStatus;
use App\Models\Driver;
use App\Models\Ride;
use App\Models\RideDriverOffer;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\RideService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;
use Tests\Concerns\MakesRideActors;
use Tests\TestCase;

/**
 * Women's mode (a rider asks for a female captain; a male captain needs her yes) and
 * family rides (children, child seat).
 */
class WomenModeTest extends TestCase
{
    use MakesRideActors, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'sync', 'women_mode.enabled' => true]);
        $this->makeActors();
        $this->driver->update(['gender' => 'male']);
    }

    private function captain(array $attrs = [], float $lat = 30.0650): Driver
    {
        $user = User::factory()->create();
        $driver = Driver::factory()->create(array_merge([
            'user_id' => $user->id,
            'latitude' => $lat,
            'longitude' => 31.2400,
            'is_online' => true,
            'status' => 'approved',
            'is_approved' => true,
            'is_verified' => true,
            'is_active' => true,
        ], $attrs));
        Vehicle::factory()->create([
            'driver_id' => $driver->id,
            'vehicle_type_id' => $this->vehicleType->id,
            'is_active' => true,
            'status' => 'active',
        ]);

        return $driver;
    }

    private function femaleCaptain(array $attrs = []): Driver
    {
        return $this->captain(array_merge([
            'gender' => 'female',
            'female_only' => true,
            'women_mode_approved_at' => now(),
        ], $attrs), 30.0700);
    }

    private function ride(array $attrs = []): Ride
    {
        return Ride::factory()->create(array_merge([
            'rider_id' => $this->riderUser->id,
            'vehicle_type_id' => $this->vehicleType->id,
            'status' => RideStatus::SearchingDriver,
            'pickup_latitude' => 30.0600,
            'pickup_longitude' => 31.2400,
        ], $attrs));
    }

    private function womensRide(array $attrs = []): Ride
    {
        return $this->ride(array_merge([
            'women_mode' => true,
            'gender_match_state' => 'searching_female',
        ], $attrs));
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->roles()->attach(Role::findOrCreate('admin')->id);

        return $admin;
    }

    private function bookingPayload(array $extra = []): array
    {
        return array_merge([
            'pickup_latitude' => 30.0600,
            'pickup_longitude' => 31.2400,
            'pickup_address' => 'Dokki, Giza',
            'destination_latitude' => 30.0444,
            'destination_longitude' => 31.2357,
            'destination_address' => 'Tahrir Square, Cairo',
            'vehicle_type_id' => $this->vehicleType->id,
        ], $extra);
    }

    public function test_womens_mode_offers_the_ride_to_an_approved_female_captain_only(): void
    {
        Queue::fake();
        $female = $this->femaleCaptain();
        $ride = $this->womensRide();

        $offer = app(RideService::class)->dispatchRide($ride);

        $this->assertNotNull($offer);
        $this->assertSame($female->id, $offer->driver_id);
    }

    public function test_a_female_captain_without_admin_approval_is_not_offered_womens_mode_rides(): void
    {
        Queue::fake();
        $this->captain(['gender' => 'female', 'female_only' => true, 'women_mode_approved_at' => null]);
        $ride = $this->womensRide();

        $this->assertNull(app(RideService::class)->dispatchRide($ride));
        $this->assertSame(0, RideDriverOffer::where('ride_id', $ride->id)->count());
    }

    public function test_a_male_captain_is_never_offered_a_womens_mode_ride(): void
    {
        Queue::fake();
        $ride = $this->womensRide();

        $this->assertNull(app(RideService::class)->dispatchRide($ride));
        $this->assertSame(0, RideDriverOffer::where('ride_id', $ride->id)->count());
        $this->assertSame(RideStatus::SearchingDriver, $ride->fresh()->status);
    }

    public function test_consent_is_not_requested_during_the_grace_period(): void
    {
        Queue::fake();
        $ride = $this->womensRide();

        app(RideService::class)->dispatchRide($ride);

        $this->assertNull($ride->fresh()->consent_requested_at);
    }

    public function test_consent_is_requested_when_no_female_captain_is_free(): void
    {
        Queue::fake();
        $ride = $this->womensRide(['created_at' => now()->subSeconds(90)]);

        app(RideService::class)->dispatchRide($ride);

        $fresh = $ride->fresh();
        $this->assertSame('awaiting_consent', $fresh->gender_match_state);
        $this->assertNotNull($fresh->consent_requested_at);
        $this->assertSame(RideStatus::SearchingDriver, $fresh->status);
        $this->assertDatabaseHas('notifications', ['type' => 'gender_consent_needed', 'notifiable_id' => $this->riderUser->id]);
    }

    public function test_a_rider_who_never_answers_is_released_after_the_max_wait(): void
    {
        Queue::fake();
        $ride = $this->womensRide([
            'created_at' => now()->subSeconds(config('women_mode.max_wait_seconds') + 120),
            'consent_requested_at' => now()->subSeconds(config('women_mode.max_wait_seconds') + 60),
            'gender_match_state' => 'awaiting_consent',
        ]);

        app(RideService::class)->dispatchRide($ride);

        $this->assertSame(RideStatus::Cancelled, $ride->fresh()->status);
    }

    public function test_rider_allowing_a_male_captain_gets_the_ride_offered_to_him(): void
    {
        Queue::fake();
        $ride = $this->womensRide([
            'gender_match_state' => 'awaiting_consent',
            'consent_requested_at' => now()->subMinute(),
        ]);

        $this->actingAs($this->riderUser)
            ->postJson("/api/v1/rides/{$ride->id}/gender-consent", ['allow' => true])
            ->assertOk()
            ->assertJsonPath('data.womenMode.maleCaptainConsent', true);

        $ride->refresh();
        $this->assertTrue((bool) $ride->male_captain_consent);
        $this->assertSame('consented', $ride->gender_match_state);

        $offer = RideDriverOffer::where('ride_id', $ride->id)->first();
        $this->assertNotNull($offer);
        $this->assertSame($this->driver->id, $offer->driver_id);
    }

    public function test_rider_refusing_a_male_captain_keeps_the_search_on_female_captains(): void
    {
        Queue::fake();
        $ride = $this->womensRide([
            'gender_match_state' => 'awaiting_consent',
            'consent_requested_at' => now()->subMinute(),
        ]);

        $this->actingAs($this->riderUser)
            ->postJson("/api/v1/rides/{$ride->id}/gender-consent", ['allow' => false])
            ->assertOk();

        $ride->refresh();
        $this->assertFalse((bool) $ride->male_captain_consent);
        $this->assertSame('searching_female', $ride->gender_match_state);
        $this->assertSame(0, RideDriverOffer::where('ride_id', $ride->id)->count());
    }

    public function test_consent_endpoint_refuses_a_ride_that_is_not_womens_mode(): void
    {
        $ride = $this->ride();

        $this->actingAs($this->riderUser)
            ->postJson("/api/v1/rides/{$ride->id}/gender-consent", ['allow' => true])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'NOT_WOMENS_MODE');
    }

    public function test_a_male_captain_cannot_accept_without_consent(): void
    {
        // An offer he should not have: she chose women's mode and has not allowed a male captain.
        $ride = $this->womensRide();
        RideDriverOffer::create(['ride_id' => $ride->id, 'driver_id' => $this->driver->id, 'status' => 'pending']);

        $this->actingAs($this->driverUser)
            ->postJson("/api/v1/driver/rides/{$ride->id}/accept")
            ->assertStatus(403);

        $this->assertNull($ride->fresh()->driver_id);
    }

    public function test_an_approved_female_captain_is_marked_as_the_gender_match(): void
    {
        $female = $this->femaleCaptain();
        $ride = $this->womensRide();
        RideDriverOffer::create(['ride_id' => $ride->id, 'driver_id' => $female->id, 'status' => 'pending']);

        $this->actingAs(User::find($female->user_id))
            ->postJson("/api/v1/driver/rides/{$ride->id}/accept")
            ->assertOk();

        $this->assertSame('matched_female', $ride->fresh()->gender_match_state);
    }

    public function test_a_consented_male_captain_is_marked_as_such(): void
    {
        $ride = $this->womensRide(['male_captain_consent' => true, 'gender_match_state' => 'consented']);
        RideDriverOffer::create(['ride_id' => $ride->id, 'driver_id' => $this->driver->id, 'status' => 'pending']);

        $this->actingAs($this->driverUser)
            ->postJson("/api/v1/driver/rides/{$ride->id}/accept")
            ->assertOk();

        $this->assertSame('matched_male_consented', $ride->fresh()->gender_match_state);
    }

    public function test_a_child_seat_ride_only_goes_to_a_captain_who_carries_a_seat(): void
    {
        Queue::fake();
        $withSeat = $this->captain(['has_child_seat' => true, 'child_seat_type' => 'booster'], 30.0800);
        $ride = $this->ride(['with_children' => true, 'child_count' => 2, 'child_seat_required' => true]);

        $offer = app(RideService::class)->dispatchRide($ride);

        $this->assertNotNull($offer);
        $this->assertSame($withSeat->id, $offer->driver_id);
    }

    public function test_a_captain_without_a_child_seat_cannot_accept_a_child_seat_ride(): void
    {
        $ride = $this->ride(['with_children' => true, 'child_count' => 1, 'child_seat_required' => true]);
        RideDriverOffer::create(['ride_id' => $ride->id, 'driver_id' => $this->driver->id, 'status' => 'pending']);

        $this->actingAs($this->driverUser)
            ->postJson("/api/v1/driver/rides/{$ride->id}/accept")
            ->assertStatus(403);

        $this->assertNull($ride->fresh()->driver_id);
    }

    public function test_a_child_seat_needs_children_on_the_booking(): void
    {
        $this->actingAs($this->riderUser)
            ->postJson('/api/v1/rides', $this->bookingPayload(['child_seat_required' => true]))
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'CHILD_SEAT_WITHOUT_CHILDREN');
    }

    public function test_a_womens_mode_family_booking_saves_what_she_asked_for(): void
    {
        $this->actingAs($this->riderUser)
            ->postJson('/api/v1/rides', $this->bookingPayload([
                'women_mode' => true,
                'with_children' => true,
                'child_count' => 2,
                'child_seat_required' => true,
            ]))
            ->assertCreated();

        $ride = Ride::where('rider_id', $this->riderUser->id)->latest('id')->first();
        $this->assertNotNull($ride);
        $this->assertTrue((bool) $ride->women_mode);
        $this->assertSame('searching_female', $ride->gender_match_state);
        $this->assertTrue((bool) $ride->with_children);
        $this->assertSame(2, (int) $ride->child_count);
        $this->assertTrue((bool) $ride->child_seat_required);
    }

    public function test_a_booking_without_womens_mode_stays_ordinary(): void
    {
        $this->actingAs($this->riderUser)
            ->postJson('/api/v1/rides', $this->bookingPayload())
            ->assertCreated();

        $ride = Ride::where('rider_id', $this->riderUser->id)->latest('id')->first();
        $this->assertFalse((bool) $ride->women_mode);
        $this->assertNull($ride->gender_match_state);
    }

    public function test_availability_reports_the_female_captains_nearby(): void
    {
        $this->femaleCaptain();

        $this->actingAs($this->riderUser)
            ->getJson('/api/v1/rides/women-mode/availability?latitude=30.0600&longitude=31.2400&vehicle_type_id='.$this->vehicleType->id)
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.female_captains_available', 1);
    }

    public function test_an_admin_grants_and_removes_womens_mode(): void
    {
        $admin = $this->admin();
        $captain = $this->captain(['gender' => 'female']);

        $this->actingAs($admin)
            ->postJson("/api/v1/admin/drivers/{$captain->id}/women-mode", [
                'approved' => true,
                'has_child_seat' => true,
                'child_seat_type' => 'seat',
            ])
            ->assertOk()
            ->assertJsonPath('data.womenMode.approved', true);

        $captain->refresh();
        $this->assertTrue((bool) $captain->female_only);
        $this->assertNotNull($captain->women_mode_approved_at);
        $this->assertSame($admin->id, (int) $captain->women_mode_approved_by);
        $this->assertTrue((bool) $captain->has_child_seat);
        $this->assertDatabaseHas('notifications', ['type' => 'women_mode_approved', 'notifiable_id' => $captain->user_id]);

        $this->actingAs($admin)
            ->postJson("/api/v1/admin/drivers/{$captain->id}/women-mode", ['approved' => false])
            ->assertOk();

        $captain->refresh();
        $this->assertFalse((bool) $captain->female_only);
        $this->assertNull($captain->women_mode_approved_at);
        $this->assertNull($captain->women_mode_approved_by);
        $this->assertDatabaseHas('notifications', ['type' => 'women_mode_removed', 'notifiable_id' => $captain->user_id]);
    }

    public function test_a_rider_cannot_grant_womens_mode(): void
    {
        $captain = $this->captain(['gender' => 'female']);

        $this->actingAs($this->riderUser)
            ->postJson("/api/v1/admin/drivers/{$captain->id}/women-mode", ['approved' => true])
            ->assertForbidden();
    }

    public function test_a_captain_cannot_grant_it_to_herself(): void
    {
        $this->actingAs($this->driverUser)
            ->postJson("/api/v1/admin/drivers/{$this->driver->id}/women-mode", ['approved' => true])
            ->assertForbidden();
    }

    public function test_admin_stats_count_womens_mode_and_family_rides(): void
    {
        $this->womensRide(['gender_match_state' => 'matched_female', 'driver_id' => $this->driver->id]);
        $this->womensRide(['with_children' => true, 'child_count' => 1, 'child_seat_required' => true, 'gender_match_state' => 'awaiting_consent']);

        $this->actingAs($this->admin())
            ->getJson('/api/v1/admin/women-mode/stats')
            ->assertOk()
            ->assertJsonPath('data.asked', 2)
            ->assertJsonPath('data.matched_female', 1)
            ->assertJsonPath('data.awaiting_consent_now', 1)
            ->assertJsonPath('data.family_rides', 1)
            ->assertJsonPath('data.child_seat_required', 1);
    }

    public function test_captain_gender_stays_in_the_ride_payload_by_default(): void
    {
        $ride = $this->ride(['driver_id' => $this->driver->id, 'status' => RideStatus::DriverAssigned]);

        $this->actingAs($this->riderUser)
            ->getJson("/api/v1/rides/{$ride->id}")
            ->assertOk()
            ->assertJsonPath('data.driver.gender', 'male');
    }

    public function test_captain_gender_can_be_hidden_on_ordinary_rides(): void
    {
        config(['women_mode.hide_captain_gender' => true]);
        $ride = $this->ride(['driver_id' => $this->driver->id, 'status' => RideStatus::DriverAssigned]);

        $this->actingAs($this->riderUser)
            ->getJson("/api/v1/rides/{$ride->id}")
            ->assertOk()
            ->assertJsonPath('data.driver.gender', null);

        $womensRide = $this->womensRide(['driver_id' => $this->driver->id, 'male_captain_consent' => true, 'gender_match_state' => 'matched_male_consented']);

        $this->actingAs($this->riderUser)
            ->getJson("/api/v1/rides/{$womensRide->id}")
            ->assertOk()
            ->assertJsonPath('data.driver.gender', 'male');
    }
}
