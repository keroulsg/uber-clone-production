<?php

namespace Tests\Feature;

use App\Enums\RideStatus;
use App\Models\Rating;
use App\Models\Ride;
use App\Models\Rider;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\MakesRideActors;
use Tests\TestCase;

class TwoWayRatingTest extends TestCase
{
    use MakesRideActors, RefreshDatabase;

    private Ride $ride;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeActors();
        $this->ride = Ride::factory()->create([
            'rider_id' => $this->riderUser->id, 'driver_id' => $this->driver->id, 'vehicle_type_id' => $this->vehicleType->id,
            'vehicle_id' => $this->vehicle->id, 'status' => RideStatus::RideCompleted, 'payment_method' => 'cash',
        ]);
    }

    private function asDriver()
    {
        Sanctum::actingAs($this->driver->user);

        return $this;
    }

    public function test_both_sides_rate_once_and_averages_update(): void
    {
        $this->actAsRider()->postJson('/api/v1/ratings/driver', ['ride_id' => $this->ride->id, 'rating' => 4])->assertStatus(201);
        $this->assertEquals(4.0, (float) $this->driver->fresh()->average_rating);

        $this->asDriver()->postJson('/api/v1/ratings/rider', ['ride_id' => $this->ride->id, 'rating' => 2, 'comment' => 'late to pickup'])->assertStatus(201);
        $this->assertEquals(2.0, (float) Rider::where('user_id', $this->riderUser->id)->first()->average_rating);

        $this->postJson('/api/v1/ratings/rider', ['ride_id' => $this->ride->id, 'rating' => 5])->assertStatus(409);
        $this->actAsRider()->postJson('/api/v1/ratings/driver', ['ride_id' => $this->ride->id, 'rating' => 5])->assertStatus(409);
        $this->assertEquals(2, Rating::count());
    }

    public function test_only_participants_can_rate_and_only_after_completion(): void
    {
        $stranger = User::factory()->create();
        Sanctum::actingAs($stranger);
        $this->postJson('/api/v1/ratings/driver', ['ride_id' => $this->ride->id, 'rating' => 1])->assertStatus(403);
        $this->postJson('/api/v1/ratings/rider', ['ride_id' => $this->ride->id, 'rating' => 1])->assertStatus(403);

        // The rider cannot rate "as driver" and the driver cannot rate "as rider"
        $this->actAsRider()->postJson('/api/v1/ratings/rider', ['ride_id' => $this->ride->id, 'rating' => 1])->assertStatus(403);
        $this->asDriver()->postJson('/api/v1/ratings/driver', ['ride_id' => $this->ride->id, 'rating' => 1])->assertStatus(403);

        $this->ride->update(['status' => RideStatus::RideStarted]);
        $this->actAsRider()->postJson('/api/v1/ratings/driver', ['ride_id' => $this->ride->id, 'rating' => 5])->assertStatus(422);
        $this->assertEquals(0, Rating::count());
    }

    public function test_stars_must_be_1_to_5(): void
    {
        $this->actAsRider();
        foreach ([0, 6, 'x'] as $v) {
            $this->postJson('/api/v1/ratings/driver', ['ride_id' => $this->ride->id, 'rating' => $v])->assertStatus(422);
        }
    }

    public function test_database_refuses_a_second_rating_for_the_same_side(): void
    {
        $this->actAsRider()->postJson('/api/v1/ratings/driver', ['ride_id' => $this->ride->id, 'rating' => 4])->assertStatus(201);
        $this->expectException(UniqueConstraintViolationException::class);
        Rating::create(['ride_id' => $this->ride->id, 'rater_id' => $this->riderUser->id, 'rater_type' => 'rider', 'rating' => 1]);
    }

    public function test_a_riders_received_ratings_are_private(): void
    {
        $this->asDriver()->postJson('/api/v1/ratings/rider', ['ride_id' => $this->ride->id, 'rating' => 3, 'comment' => 'ok'])->assertStatus(201);
        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/v1/ratings/rider/{$this->riderUser->id}")->assertStatus(403);
        $this->actAsRider()->getJson("/api/v1/ratings/rider/{$this->riderUser->id}")->assertOk();
        $this->getJson('/api/v1/ratings/rider/me')->assertOk()->assertJsonPath('data.meta.totalReviews', 1);
    }

    public function test_login_ignores_email_case_and_spaces(): void
    {
        $u = User::factory()->create(['email' => 'driver@test.com', 'password' => bcrypt('password123')]);
        foreach (['driver@test.com', 'Driver@Test.com', ' driver@test.com '] as $e) {
            $this->postJson('/api/v1/auth/login', ['email' => $e, 'password' => 'password123'])->assertOk();
        }
        $this->postJson('/api/v1/auth/login', ['email' => 'driver@test.com', 'password' => 'wrong'])->assertStatus(401);
    }

    public function test_login_reports_driver_role_for_seeded_demo_accounts(): void
    {
        $this->app['env'] = 'local';
        $this->seed(DemoSeeder::class);
        $this->seed(DemoSeeder::class); // safe to run twice
        $r = $this->postJson('/api/v1/auth/login', ['email' => 'driver@test.com', 'password' => 'password123'])->assertOk();
        $this->assertContains('driver', $r->json('data.user.roles'));
        $r->assertJsonPath('data.user.isDriver', true)->assertJsonPath('data.user.isRider', false);
        $r = $this->postJson('/api/v1/auth/login', ['email' => 'rider@test.com', 'password' => 'password123'])->assertOk();
        $this->assertEquals(['rider'], $r->json('data.user.roles'));
        $r = $this->postJson('/api/v1/auth/login', ['email' => 'admin@test.com', 'password' => 'password123'])->assertOk();
        $this->assertEquals(['admin'], $r->json('data.user.roles'));
    }
}
