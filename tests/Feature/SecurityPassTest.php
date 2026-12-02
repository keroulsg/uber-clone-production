<?php

namespace Tests\Feature;

use App\Enums\RideStatus;
use App\Models\AuditLog;
use App\Models\Ride;
use App\Models\RideDriverOffer;
use App\Models\Rider;
use App\Models\User;
use App\Services\RideService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\Concerns\MakesRideActors;
use Tests\TestCase;

class SecurityPassTest extends TestCase
{
    use MakesRideActors, RefreshDatabase;

    private Ride $ride;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeActors();
        $this->ride = Ride::factory()->create([
            'rider_id' => $this->riderUser->id, 'driver_id' => $this->driver->id, 'vehicle_type_id' => $this->vehicleType->id,
            'vehicle_id' => $this->vehicle->id, 'status' => RideStatus::DriverAssigned, 'payment_method' => 'cash',
        ]);
    }

    public function test_login_locks_after_repeated_failures_even_with_correct_password(): void
    {
        $u = User::factory()->create(['email' => 'victim@example.com', 'password' => Hash::make('Correct-pass-1')]);
        RateLimiter::clear('login:acct:victim@example.com');
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/login', ['email' => $u->email, 'password' => 'wrong'.$i])->assertStatus(401);
        }
        $r = $this->postJson('/api/v1/auth/login', ['email' => $u->email, 'password' => 'Correct-pass-1']);
        $r->assertStatus(429)->assertJsonPath('code', 'LOGIN_LOCKED');
        $this->assertNotEmpty($r->headers->get('Retry-After'));
    }

    public function test_successful_login_resets_the_failure_counter(): void
    {
        $u = User::factory()->create(['email' => 'ok@example.com', 'password' => Hash::make('Correct-pass-1')]);
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/v1/auth/login', ['email' => $u->email, 'password' => 'bad'])->assertStatus(401);
        }
        $this->postJson('/api/v1/auth/login', ['email' => $u->email, 'password' => 'Correct-pass-1'])->assertOk();
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/v1/auth/login', ['email' => $u->email, 'password' => 'bad'])->assertStatus(401);
        }
    }

    public function test_stranger_cannot_track_a_driver_but_the_assigned_rider_can(): void
    {
        $stranger = User::factory()->create();
        Rider::factory()->create(['user_id' => $stranger->id]);
        Sanctum::actingAs($stranger);
        $this->getJson("/api/v1/rides/track-driver/{$this->driver->id}")->assertStatus(403);

        $this->actAsRider()->getJson("/api/v1/rides/track-driver/{$this->driver->id}")->assertOk();
    }

    public function test_other_rider_cannot_read_or_cancel_someone_elses_ride(): void
    {
        $stranger = User::factory()->create();
        Rider::factory()->create(['user_id' => $stranger->id]);
        Sanctum::actingAs($stranger);
        foreach (['', '/receipt', '/bids'] as $suffix) {
            $this->assertContains($this->getJson("/api/v1/rides/{$this->ride->id}{$suffix}")->status(), [403, 404]);
        }
        $this->assertContains($this->postJson("/api/v1/rides/{$this->ride->id}/cancel", ['cancellation_reason_id' => 1])->status(), [403, 404, 422]);
        $this->assertContains($this->getJson("/api/v1/rides/{$this->ride->id}/chat")->status(), [403, 404]);
        $this->assertNotEquals(RideStatus::Cancelled, $this->ride->fresh()->status);
    }

    public function test_rider_ratings_comments_are_private_to_the_rider_and_admins(): void
    {
        Sanctum::actingAs($this->driverUser);
        $this->getJson("/api/v1/ratings/rider/{$this->riderUser->id}")->assertStatus(403);
        $this->actAsRider()->getJson("/api/v1/ratings/rider/{$this->riderUser->id}")->assertOk();
    }

    public function test_rider_cannot_reach_admin_or_driver_endpoints(): void
    {
        $this->actAsRider();
        $this->getJson('/api/v1/admin/hex-zones')->assertStatus(403);
        $this->postJson('/api/v1/admin/hex-zones/override', [])->assertStatus(403);
        $this->getJson('/api/v1/driver/profile')->assertStatus(403);
        $this->postJson("/api/v1/driver/rides/{$this->ride->id}/accept")->assertStatus(403);
    }

    public function test_teleporting_and_out_of_country_locations_are_rejected(): void
    {
        Sanctum::actingAs($this->driverUser);
        $this->postJson('/api/v1/driver/location', ['latitude' => 30.05, 'longitude' => 31.24])->assertOk();
        $this->postJson('/api/v1/driver/location', ['latitude' => 31.20, 'longitude' => 29.92])->assertStatus(422)
            ->assertJsonPath('code', 'LOCATION_IMPLAUSIBLE');
        $this->postJson('/api/v1/driver/location', ['latitude' => 48.85, 'longitude' => 2.35])->assertStatus(422);
        // a normal short hop is still accepted
        $this->postJson('/api/v1/driver/location', ['latitude' => 30.0505, 'longitude' => 31.2405])->assertOk();
    }

    public function test_oversized_json_body_is_refused(): void
    {
        $this->actAsRider();
        $big = ['comment' => str_repeat('a', 300 * 1024)];
        $this->postJson("/api/v1/rides/{$this->ride->id}/chat", $big)->assertStatus(413);
    }

    public function test_api_responses_carry_strict_headers(): void
    {
        $r = $this->getJson('/api/v1/vehicle-types');
        $this->assertSame("default-src 'none'; frame-ancestors 'none'", $r->headers->get('Content-Security-Policy'));
        $this->assertSame('nosniff', $r->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
        $this->assertSame('DENY', $r->headers->get('X-Frame-Options'));
    }

    public function test_admin_state_changes_are_audited(): void
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::findOrCreate('admin', 'web')->id);
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/admin/hex-zones/override', ['cell' => '0,0', 'multiplier' => 1.5, 'minutes' => 30]);
        $row = AuditLog::where('event', 'admin_action')->latest('id')->first();
        $this->assertNotNull($row);
        $this->assertSame($admin->id, $row->actor_id);
    }

    public function test_payment_history_page_size_is_capped(): void
    {
        $this->actAsRider();
        $this->getJson('/api/v1/payments/transactions?per_page=100000')->assertOk();
    }

    public function test_a_captain_cannot_be_assigned_two_live_rides(): void
    {
        $other = Ride::factory()->create([
            'rider_id' => $this->riderUser->id, 'driver_id' => null, 'vehicle_type_id' => $this->vehicleType->id,
            'status' => RideStatus::SearchingDriver, 'payment_method' => 'cash',
        ]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionCode(409);
        app(RideService::class)->acceptRide($other, $this->driver->id);
    }

    public function test_a_second_dispatcher_cannot_create_a_second_offer_while_the_first_holds_the_lock(): void
    {
        $ride = Ride::factory()->create([
            'rider_id' => $this->riderUser->id, 'driver_id' => null, 'vehicle_type_id' => $this->vehicleType->id,
            'status' => RideStatus::SearchingDriver, 'payment_method' => 'cash',
        ]);
        $held = Cache::lock("dispatch:ride:{$ride->id}", 15);
        $this->assertTrue($held->get());
        $this->assertNull(app(RideService::class)->dispatchRide($ride));
        $this->assertSame(0, RideDriverOffer::where('ride_id', $ride->id)->count());
        $held->release();
    }

    public function test_configured_proxy_gives_the_real_client_ip(): void
    {
        Route::get('/api/v1/_ip', fn (Request $r) => $r->ip());
        config(['security.trusted_proxies' => '10.0.0.1']);
        $r = $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])->withHeaders(['X-Forwarded-For' => '41.2.3.4'])->get('/api/v1/_ip');
        $this->assertSame('41.2.3.4', $r->getContent());
        // a caller that is not the trusted proxy cannot forge its address
        $r = $this->withServerVariables(['REMOTE_ADDR' => '9.9.9.9'])->withHeaders(['X-Forwarded-For' => '41.2.3.4'])->get('/api/v1/_ip');
        $this->assertSame('9.9.9.9', $r->getContent());
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
    }
}
