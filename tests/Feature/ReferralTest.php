<?php

namespace Tests\Feature;

use App\Enums\RideStatus;
use App\Models\Referral;
use App\Models\Ride;
use App\Models\User;
use App\Services\RideService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\Concerns\MakesRideActors;
use Tests\TestCase;

class ReferralTest extends TestCase
{
    use MakesRideActors, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeActors();
    }

    private function register(array $over = [])
    {
        return $this->postJson('/api/v1/auth/register', array_merge([
            'name' => 'New Rider', 'name_parts' => ['New', 'Rider', 'Ali', 'Hassan'],
            'national_id' => $this->freshNationalId(),
            'email' => 'new@example.com', 'phone' => '01055555555',
            'password' => 'password123', 'password_confirmation' => 'password123', 'role' => 'rider',
        ], $over));
    }

    public function test_user_gets_a_stable_unambiguous_code_and_stats(): void
    {
        $a = $this->actAsRider()->getJson('/api/v1/referrals/me')->assertOk()->json('data');
        $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{8}$/', $a['code']);
        $this->assertEquals(0, $a['invited']);
        $this->assertEquals($a['code'], $this->getJson('/api/v1/referrals/me')->json('data.code'));
    }

    public function test_signup_with_a_code_creates_a_pending_referral_and_bad_codes_are_refused(): void
    {
        $code = $this->actAsRider()->getJson('/api/v1/referrals/me')->json('data.code');

        $this->register(['referral_code' => 'ZZZZZZZZ'])->assertStatus(422);
        $this->register(['referral_code' => strtolower($code)])->assertStatus(422); // codes are upper case; exact match only
        $this->register(['referral_code' => $code])->assertStatus(201);

        $ref = Referral::first();
        $this->assertEquals($this->riderUser->id, $ref->referrer_id);
        $this->assertEquals('pending', $ref->status);
        $this->assertEquals(1, $this->actAsRider()->getJson('/api/v1/referrals/me')->json('data.invited'));
    }

    public function test_signup_without_a_code_still_works(): void
    {
        $this->register()->assertStatus(201);
        $this->assertEquals(0, Referral::count());
    }

    private function completeRideFor(User $rider, float $fare): Ride
    {
        $ride = Ride::factory()->create([
            'rider_id' => $rider->id, 'driver_id' => $this->driver->id, 'vehicle_type_id' => $this->vehicleType->id,
            'vehicle_id' => $this->vehicle->id, 'status' => RideStatus::RideStarted, 'payment_method' => 'cash',
            'estimated_distance' => 5, 'estimated_duration' => 10, 'agreed_fare' => $fare,
        ]);
        app(RideService::class)->completeRide($ride->id, 5, 10);

        return $ride;
    }

    public function test_first_real_ride_qualifies_the_referral_once_and_admin_rewards_once(): void
    {
        $code = $this->actAsRider()->getJson('/api/v1/referrals/me')->json('data.code');
        $new = User::find($this->register(['referral_code' => $code])->json('data.user.id'));

        $this->completeRideFor($new, 20); // below the minimum fare: does not count
        $this->assertEquals('pending', Referral::first()->status);

        $ride = $this->completeRideFor($new, 80);
        $ref = Referral::first();
        $this->assertEquals('qualified', $ref->status);
        $this->assertEquals($ride->id, $ref->qualified_ride_id);
        $this->assertDatabaseHas('notifications', ['type' => 'referral_qualified', 'notifiable_id' => $this->riderUser->id]);

        $this->completeRideFor($new, 90); // a second ride changes nothing
        $this->assertEquals($ride->id, $ref->fresh()->qualified_ride_id);

        $admin = User::factory()->create();
        $admin->roles()->attach(Role::findOrCreate('admin')->id);
        $this->actAsRider()->postJson("/api/v1/admin/referrals/{$ref->id}/reward")->assertStatus(403);
        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/admin/referrals/{$ref->id}/reward", ['reward_amount' => 25])->assertOk()->assertJsonPath('data.status', 'rewarded');
        $this->postJson("/api/v1/admin/referrals/{$ref->id}/reward")->assertStatus(409);
        $this->assertEquals(25.0, (float) $ref->fresh()->reward_amount);
    }

    public function test_reward_requires_a_qualified_referral(): void
    {
        $code = $this->actAsRider()->getJson('/api/v1/referrals/me')->json('data.code');
        $this->register(['referral_code' => $code])->assertStatus(201);
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::findOrCreate('admin')->id);
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/admin/referrals/'.Referral::first()->id.'/reward')->assertStatus(409);
    }
}
