<?php

namespace Tests\Feature;

use App\Enums\RideStatus;
use App\Jobs\NotifySosContacts;
use App\Models\EmergencyContact;
use App\Models\Ride;
use App\Models\SosAlert;
use App\Models\User;
use App\Services\Otp\OtpSender;
use App\Services\Otp\OtpService;
use App\Services\TripShareService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\Concerns\MakesRideActors;
use Tests\TestCase;

class SafetyTest extends TestCase
{
    use MakesRideActors, RefreshDatabase;

    private Ride $ride;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeActors();
        $this->ride = Ride::factory()->create([
            'rider_id' => $this->riderUser->id, 'driver_id' => $this->driver->id, 'vehicle_type_id' => $this->vehicleType->id,
            'vehicle_id' => $this->vehicle->id, 'status' => RideStatus::RideStarted,
        ]);
    }

    private function admin(): User
    {
        $a = User::factory()->create();
        $a->roles()->attach(Role::findOrCreate('admin')->id);

        return $a;
    }

    public function test_emergency_contacts_are_private_limited_and_deduplicated(): void
    {
        $this->actAsRider();
        $this->postJson('/api/v1/emergency-contacts', ['name' => 'Mum', 'phone' => '01012345678'])->assertStatus(201)->assertJsonPath('data.phone', '+201012345678');
        $this->postJson('/api/v1/emergency-contacts', ['name' => 'Mum again', 'phone' => '+201012345678'])->assertStatus(422);
        $this->postJson('/api/v1/emergency-contacts', ['name' => 'x', 'phone' => 'abc'])->assertStatus(422);
        foreach (range(1, 4) as $i) {
            $this->postJson('/api/v1/emergency-contacts', ['name' => "c$i", 'phone' => '0101111000'.$i])->assertStatus(201);
        }
        $this->postJson('/api/v1/emergency-contacts', ['name' => 'sixth', 'phone' => '01099999999'])->assertStatus(422);

        $id = EmergencyContact::first()->id;
        $this->actAsDriver()->deleteJson("/api/v1/emergency-contacts/{$id}")->assertStatus(404); // not theirs
        $this->actAsDriver()->getJson('/api/v1/emergency-contacts')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_trip_share_link_shows_only_what_a_contact_needs_and_can_be_revoked(): void
    {
        $url = $this->actAsRider()->postJson("/api/v1/trips/{$this->ride->id}/share")->assertStatus(201)->json('data');
        $token = $url['token'];

        $res = $this->getJson("/api/v1/trip-share/{$token}")->assertOk()->json('data');
        $this->assertTrue($res['live']);
        $this->assertEquals('ride_started', $res['status']);
        $this->assertArrayHasKey('lat', $res['driver']['location']);
        $json = json_encode($res);
        foreach ([$this->riderUser->email, $this->driverUser->email, (string) $this->driverUser->phone] as $private) {
            $this->assertStringNotContainsString($private, $json);
        }
        $this->assertArrayNotHasKey('rider', $res);

        // Same link is reused
        $this->actAsRider()->postJson("/api/v1/trips/{$this->ride->id}/share")->assertJsonPath('data.token', $token);

        $this->actAsRider()->deleteJson("/api/v1/trips/{$this->ride->id}/share")->assertOk();
        $this->getJson("/api/v1/trip-share/{$token}")->assertStatus(404);
    }

    public function test_share_link_expires_and_unknown_tokens_404_and_outsiders_cannot_create_one(): void
    {
        $token = $this->actAsRider()->postJson("/api/v1/trips/{$this->ride->id}/share")->json('data.token');
        $this->travel(13)->hours();
        $this->getJson("/api/v1/trip-share/{$token}")->assertStatus(404);
        $this->getJson('/api/v1/trip-share/nope')->assertStatus(404);

        Sanctum::actingAs(User::factory()->create());
        $this->postJson("/api/v1/trips/{$this->ride->id}/share")->assertStatus(404);
    }

    public function test_location_is_hidden_once_the_trip_is_over(): void
    {
        $token = $this->actAsRider()->postJson("/api/v1/trips/{$this->ride->id}/share")->json('data.token');
        $this->ride->update(['status' => RideStatus::RideCompleted]);
        $res = $this->getJson("/api/v1/trip-share/{$token}")->assertOk()->json('data');
        $this->assertFalse($res['live']);
        $this->assertNull($res['driver']['location']);
    }

    public function test_sos_alerts_admins_queues_contact_sms_and_dedupes(): void
    {
        Queue::fake();
        $admin = $this->admin();
        EmergencyContact::create(['user_id' => $this->riderUser->id, 'name' => 'Mum', 'phone' => '+201012345678']);

        $r = $this->actAsRider()->postJson('/api/v1/sos', ['ride_id' => $this->ride->id, 'latitude' => 30.05, 'longitude' => 31.23])->assertStatus(201);
        $this->assertNotNull($r->json('data.share_url'));
        $this->assertEquals('122', $r->json('data.emergency_numbers.police'));
        Queue::assertPushed(NotifySosContacts::class, 1);

        $alert = SosAlert::first();
        $this->assertEquals('rider', $alert->role);
        $this->assertDatabaseHas('notifications', ['type' => 'sos_alert', 'notifiable_id' => $admin->id]);

        $this->postJson('/api/v1/sos', ['ride_id' => $this->ride->id, 'latitude' => 30.06, 'longitude' => 31.24])->assertStatus(200);
        $this->assertEquals(1, SosAlert::count());
        $this->assertEqualsWithDelta(30.06, (float) $alert->fresh()->latitude, 0.0001);
        Queue::assertPushed(NotifySosContacts::class, 1);
    }

    public function test_driver_sos_and_sos_for_someone_elses_ride_is_refused(): void
    {
        Queue::fake();
        $this->actAsDriver()->postJson('/api/v1/sos', ['ride_id' => $this->ride->id, 'latitude' => 30.05, 'longitude' => 31.23])->assertStatus(201);
        $this->assertEquals('driver', SosAlert::first()->role);

        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/v1/sos', ['ride_id' => $this->ride->id, 'latitude' => 30.05, 'longitude' => 31.23])->assertStatus(404);
        $this->assertEquals(1, SosAlert::count());
    }

    public function test_contact_job_texts_every_contact_and_records_failure_without_crashing(): void
    {
        EmergencyContact::create(['user_id' => $this->riderUser->id, 'name' => 'A', 'phone' => '+201012345678']);
        EmergencyContact::create(['user_id' => $this->riderUser->id, 'name' => 'B', 'phone' => '+201012345679']);
        $alert = SosAlert::create(['user_id' => $this->riderUser->id, 'ride_id' => $this->ride->id, 'role' => 'rider', 'latitude' => 30.05, 'longitude' => 31.23, 'share_token' => 'tok']);

        $sent = new \ArrayObject;
        $otp = new OtpService(new class($sent) implements OtpSender
        {
            public function __construct(public \ArrayObject $sent) {}

            public function send(string $channel, string $to, string $message): void
            {
                if ($to === '+201012345679') {
                    throw new \RuntimeException('carrier rejected');
                }
                $this->sent[] = [$to, $message];
            }
        });
        (new NotifySosContacts($alert->id))->handle($otp, app(TripShareService::class));

        $this->assertCount(1, $sent);
        $this->assertStringContainsString('maps.google.com', $sent[0][1]);
        $this->assertStringContainsString('/trip-share/tok', $sent[0][1]);
        $a = $alert->fresh();
        $this->assertEquals([2, 1], [$a->contacts_total, $a->contacts_notified]);
        $this->assertEquals('carrier rejected', $a->notify_error);
    }

    public function test_admin_acknowledges_and_resolves_and_users_cannot(): void
    {
        Queue::fake();
        $this->actAsRider()->postJson('/api/v1/sos', ['latitude' => 30.05, 'longitude' => 31.23])->assertStatus(201);
        $id = SosAlert::first()->id;

        $this->actAsRider()->getJson('/api/v1/admin/sos')->assertStatus(403);
        $this->postJson("/api/v1/admin/sos/{$id}/resolve")->assertStatus(403);

        Sanctum::actingAs($this->admin());
        $this->getJson('/api/v1/admin/sos?status=open')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson("/api/v1/admin/sos/{$id}/acknowledge")->assertOk()->assertJsonPath('data.status', 'acknowledged');
        $this->postJson("/api/v1/admin/sos/{$id}/acknowledge")->assertStatus(409);
        $this->postJson("/api/v1/admin/sos/{$id}/resolve")->assertOk()->assertJsonPath('data.status', 'resolved');
        $this->getJson('/api/v1/admin/sos?status=open')->assertJsonCount(0, 'data');
    }
}
