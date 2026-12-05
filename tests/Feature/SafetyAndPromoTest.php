<?php

namespace Tests\Feature;

use App\Enums\RideStatus;
use App\Models\CallSession;
use App\Models\PromoCode;
use App\Models\Ride;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\Concerns\MakesRideActors;
use Tests\TestCase;

/** Promo codes at booking, the in-app voice call signaling, and the captain selfie check. */
class SafetyAndPromoTest extends TestCase
{
    use MakesRideActors, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'sync', 'calls.enabled' => true, 'selfie.required' => false]);
        $this->makeActors();
    }

    private function booking(array $extra = []): array
    {
        return array_merge([
            'pickup_latitude' => 30.0600,
            'pickup_longitude' => 31.2400,
            'pickup_address' => 'Dokki, Giza',
            'destination_latitude' => 30.0444,
            'destination_longitude' => 31.2357,
            'destination_address' => 'Tahrir, Cairo',
            'vehicle_type_id' => $this->vehicleType->id,
        ], $extra);
    }

    private function promo(array $attrs = []): PromoCode
    {
        return PromoCode::create(array_merge([
            'code' => 'GO10',
            'type' => 'percentage',
            'value' => 10,
            'is_active' => true,
        ], $attrs));
    }

    private function activeRide(array $attrs = []): Ride
    {
        return Ride::factory()->create(array_merge([
            'rider_id' => $this->riderUser->id,
            'vehicle_type_id' => $this->vehicleType->id,
            'driver_id' => $this->driver->id,
            'status' => RideStatus::DriverAssigned,
        ], $attrs));
    }

    public function test_a_promo_code_is_taken_off_the_quoted_fare(): void
    {
        $this->promo();

        $this->actingAs($this->riderUser)
            ->postJson('/api/v1/rides', $this->booking(['promo_code' => 'go10']))
            ->assertCreated();

        $ride = Ride::where('rider_id', $this->riderUser->id)->latest('id')->first();
        $gross = (float) ($ride->pricing_snapshot['breakdown']['total_fare'] ?? 0);

        $this->assertSame('GO10', $ride->promo_code);
        $this->assertGreaterThan(0, (float) $ride->promo_discount);
        $this->assertEqualsWithDelta($gross - (float) $ride->promo_discount, (float) $ride->estimated_fare, 0.01);
        $this->assertSame(1, (int) PromoCode::where('code', 'GO10')->first()->used_count);
    }

    public function test_an_expired_promo_code_is_ignored(): void
    {
        $this->promo(['expires_at' => now()->subDay()]);

        $this->actingAs($this->riderUser)
            ->postJson('/api/v1/rides', $this->booking(['promo_code' => 'GO10']))
            ->assertCreated();

        $ride = Ride::where('rider_id', $this->riderUser->id)->latest('id')->first();
        $this->assertNull($ride->promo_code);
        $this->assertNull($ride->promo_discount);
    }

    public function test_the_validate_endpoint_quotes_the_discount(): void
    {
        $this->promo();

        $this->actingAs($this->riderUser)
            ->postJson('/api/v1/rides/promo/validate', ['code' => 'GO10', 'fare' => 100])
            ->assertOk()
            ->assertJsonPath('data.valid', true)
            ->assertJsonPath('data.discount', 10);

        $this->actingAs($this->riderUser)
            ->postJson('/api/v1/rides/promo/validate', ['code' => 'NOPE', 'fare' => 100])
            ->assertOk()
            ->assertJsonPath('data.valid', false);
    }

    public function test_calling_is_refused_while_the_switch_is_off(): void
    {
        config(['calls.enabled' => false]);
        $ride = $this->activeRide();

        $this->actingAs($this->riderUser)
            ->postJson("/api/v1/rides/{$ride->id}/call")
            ->assertStatus(503)
            ->assertJsonPath('error_code', 'CALLING_UNAVAILABLE');
    }

    public function test_a_call_runs_through_the_server_offer_and_answer(): void
    {
        $ride = $this->activeRide();

        $start = $this->actingAs($this->riderUser)
            ->postJson("/api/v1/rides/{$ride->id}/call")
            ->assertOk()
            ->assertJsonPath('data.role', 'caller')
            ->assertJsonPath('data.status', 'ringing');

        $callId = $start->json('data.id');
        $this->assertNotEmpty($start->json('data.ice_servers'));
        $this->assertDatabaseHas('notifications', ['type' => 'call_incoming', 'notifiable_id' => $this->driverUser->id]);

        $this->actingAs($this->riderUser)
            ->postJson("/api/v1/calls/{$callId}/offer", ['sdp' => ['type' => 'offer', 'sdp' => 'v=0']])
            ->assertOk();

        $this->actingAs($this->driverUser)
            ->getJson("/api/v1/calls/{$callId}")
            ->assertOk()
            ->assertJsonPath('data.role', 'callee')
            ->assertJsonPath('data.offer.sdp', 'v=0');

        $this->actingAs($this->driverUser)
            ->postJson("/api/v1/calls/{$callId}/answer", ['sdp' => ['type' => 'answer', 'sdp' => 'v=0']])
            ->assertOk()
            ->assertJsonPath('data.status', 'active');

        $this->actingAs($this->riderUser)
            ->postJson("/api/v1/calls/{$callId}/candidate", ['candidate' => ['candidate' => 'candidate:1 1 UDP 1 10.0.0.1 5000 typ host']])
            ->assertOk();

        $this->assertCount(1, CallSession::find($callId)->ice_caller);

        $this->actingAs($this->riderUser)
            ->postJson("/api/v1/calls/{$callId}/end")
            ->assertOk()
            ->assertJsonPath('data.status', 'ended');
    }

    public function test_a_stranger_cannot_touch_the_call(): void
    {
        $ride = $this->activeRide();
        $callId = $this->actingAs($this->riderUser)->postJson("/api/v1/rides/{$ride->id}/call")->json('data.id');

        $stranger = User::factory()->create();
        $this->actingAs($stranger)->getJson("/api/v1/calls/{$callId}")->assertStatus(404);
    }

    public function test_a_captain_sends_a_selfie_for_review(): void
    {
        Storage::fake('local');

        $this->actingAs($this->driverUser)
            ->postJson('/api/v1/driver/selfie', ['file' => UploadedFile::fake()->image('me.jpg')])
            ->assertOk()
            ->assertJsonPath('data.status', 'pending');

        $this->assertSame('pending', $this->driver->fresh()->selfie_status);
    }

    public function test_the_selfie_switch_blocks_going_online_until_approved(): void
    {
        config(['selfie.required' => true]);
        $this->driver->update(['is_online' => false]);

        $this->actingAs($this->driverUser)
            ->postJson('/api/v1/driver/toggle-online')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'SELFIE_REQUIRED');

        $this->driver->update([
            'selfie_status' => 'approved',
            'selfie_expires_at' => now()->addDays(20),
        ]);

        $this->actingAs($this->driverUser)
            ->postJson('/api/v1/driver/toggle-online')
            ->assertOk();
    }

    public function test_an_admin_approves_a_selfie(): void
    {
        $this->driver->update(['selfie_status' => 'pending', 'selfie_submitted_at' => now()]);
        $admin = User::factory()->create(['is_active' => true]);
        $admin->roles()->attach(Role::findOrCreate('admin')->id);

        $this->actingAs($admin)
            ->getJson('/api/v1/admin/selfie-checks')
            ->assertOk()
            ->assertJsonPath('data.pending.0.driver_id', (string) $this->driver->id);

        $this->actingAs($admin)
            ->postJson("/api/v1/admin/drivers/{$this->driver->id}/selfie/review", ['approved' => true])
            ->assertOk();

        $this->assertSame('approved', $this->driver->fresh()->selfie_status);
        $this->assertDatabaseHas('notifications', ['type' => 'selfie_approved', 'notifiable_id' => $this->driverUser->id]);
    }

    public function test_the_selfie_photo_needs_its_signed_link(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('driver-selfies/me.png', 'fake-image-bytes');
        $this->driver->update(['selfie_path' => 'driver-selfies/me.png', 'selfie_status' => 'pending', 'selfie_submitted_at' => now()]);
        $admin = User::factory()->create(['is_active' => true]);
        $admin->roles()->attach(Role::findOrCreate('admin')->id);

        $url = $this->actingAs($admin)
            ->getJson('/api/v1/admin/selfie-checks')
            ->assertOk()
            ->json('data.pending.0.photo_url');

        $this->assertNotNull($url);
        $this->get($url)->assertOk();
        $this->get("/api/v1/safety/selfie/{$this->driver->id}")->assertForbidden();
    }
}
