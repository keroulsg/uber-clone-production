<?php

namespace Tests\Feature;

use App\Enums\RideStatus;
use App\Models\AuditLog;
use App\Models\Driver;
use App\Models\Ride;
use App\Models\RiderPenalty;
use App\Models\User;
use App\Support\InstaPayNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\Concerns\MakesRideActors;
use Tests\TestCase;

class InstaPayNumberTest extends TestCase
{
    use MakesRideActors, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeActors();
    }

    private function ride(string $method, RideStatus $s = RideStatus::DriverAssigned): Ride
    {
        return Ride::factory()->create([
            'rider_id' => $this->riderUser->id, 'driver_id' => $this->driver->id, 'vehicle_type_id' => $this->vehicleType->id,
            'vehicle_id' => $this->vehicle->id, 'status' => $s, 'payment_method' => $method, 'agreed_fare' => 70,
            'estimated_distance' => 4, 'estimated_duration' => 9,
        ]);
    }

    public function test_driver_saves_the_number_and_rider_sees_it_on_an_instapay_trip(): void
    {
        $this->actAsDriver()->postJson('/api/v1/driver/payout', ['payout_method' => 'instapay', 'payout_phone' => '01012345678', 'payout_account_name' => 'Captain'])->assertOk();
        $ride = $this->ride('instapay');
        $this->actAsRider()->getJson("/api/v1/rides/{$ride->id}")->assertOk()->assertJsonPath('data.instapayNumber', '01012345678');
    }

    public function test_cash_trip_does_not_expose_the_number(): void
    {
        $this->driver->update(['payout_phone' => '01012345678']);
        $ride = $this->ride('cash');
        $r = $this->actAsRider()->getJson("/api/v1/rides/{$ride->id}")->assertOk();
        $this->assertArrayNotHasKey('instapayNumber', $r->json('data'));
    }

    public function test_captain_taps_end_trip_and_it_completes(): void
    {
        $this->driver->update(['payout_phone' => '01012345678']);
        $ride = $this->ride('instapay', RideStatus::RideStarted);
        $this->actAsDriver()->postJson("/api/v1/driver/rides/{$ride->id}/complete", ['actual_distance' => 4, 'actual_duration' => 9])->assertOk();
        $this->assertEquals(RideStatus::RideCompleted, $ride->fresh()->status);
    }

    public function test_captain_without_a_number_cannot_take_an_instapay_trip(): void
    {
        $ride = Ride::factory()->create(['rider_id' => $this->riderUser->id, 'vehicle_type_id' => $this->vehicleType->id,
            'status' => RideStatus::SearchingDriver, 'payment_method' => 'instapay', 'agreed_fare' => 60]);
        $this->actAsDriver()->postJson("/api/v1/driver/rides/{$ride->id}/accept")->assertStatus(422)->assertJsonPath('error_code', 'INSTAPAY_NUMBER_MISSING');
    }

    public function test_number_formats_are_validated_and_normalised(): void
    {
        $this->assertSame('01012345678', InstaPayNumber::normalize('+20 101 234 5678'));
        $this->assertSame('01512345678', InstaPayNumber::normalize('٠١٥١٢٣٤٥٦٧٨'));
        $this->assertSame('kero.g@instapay', InstaPayNumber::normalize('Kero.G@InstaPay'));
        foreach (['0123', '01312345678', 'abc', '', '+1 202 555 0100', 'x@gmail.com'] as $bad) {
            $this->assertNull(InstaPayNumber::normalize($bad), $bad);
        }
    }

    public function test_invalid_instapay_number_is_rejected_and_valid_one_is_stored_normalised(): void
    {
        $this->actAsDriver()->postJson('/api/v1/driver/payout', ['payout_method' => 'instapay', 'payout_phone' => '12345'])
            ->assertStatus(422)->assertJsonPath('code', 'INSTAPAY_NUMBER_INVALID');
        $this->actAsDriver()->postJson('/api/v1/driver/payout', ['payout_method' => 'instapay', 'payout_phone' => '+201012345678'])->assertOk();
        $this->assertSame('01012345678', $this->driver->fresh()->payout_phone);
    }

    public function test_number_cannot_change_during_a_live_instapay_trip(): void
    {
        $this->driver->update(['payout_phone' => '01012345678']);
        $this->ride('instapay');
        $this->actAsDriver()->postJson('/api/v1/driver/payout', ['payout_method' => 'instapay', 'payout_phone' => '01112345678'])
            ->assertStatus(409)->assertJsonPath('code', 'INSTAPAY_NUMBER_LOCKED');
        $this->assertSame('01012345678', $this->driver->fresh()->payout_phone);
    }

    public function test_ride_shows_amount_and_number_to_pay(): void
    {
        $this->driver->update(['payout_phone' => '01012345678', 'payout_account_name' => 'Captain Kero']);
        $ride = $this->ride('instapay');
        $this->actAsRider()->getJson("/api/v1/rides/{$ride->id}")->assertOk()
            ->assertJsonPath('data.instapay.number', '01012345678')
            ->assertJsonPath('data.instapay.amount', 70)
            ->assertJsonPath('data.instapay.accountName', 'Captain Kero');
    }

    public function test_sharing_a_number_between_captains_is_flagged_in_the_audit_log(): void
    {
        $other = Driver::factory()->create(['payout_phone' => '01012345678']);
        $this->actAsDriver()->postJson('/api/v1/driver/payout', ['payout_method' => 'instapay', 'payout_phone' => '01012345678'])->assertOk();
        $this->assertTrue(AuditLog::where('event', 'instapay_number_shared')->exists());
    }

    public function test_full_paid_received_flow_with_proof(): void
    {
        Storage::fake('local');
        $this->driver->update(['payout_phone' => '01012345678']);
        $ride = $this->ride('instapay', RideStatus::RideCompleted);
        $proof = UploadedFile::fake()->image('proof.png');

        $this->actAsRider()->post("/api/v1/rides/{$ride->id}/instapay/paid", ['reference' => 'IP-12345', 'proof' => $proof], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.status', 'rider_paid')->assertJsonPath('data.has_proof', true)->assertJsonPath('data.amount', 70);

        // the captain cannot say "I paid", the rider cannot say "received"
        $this->actAsDriver()->postJson("/api/v1/rides/{$ride->id}/instapay/paid")->assertStatus(403);
        $this->actAsRider()->postJson("/api/v1/rides/{$ride->id}/instapay/received")->assertStatus(403);

        $this->actAsDriver()->postJson("/api/v1/rides/{$ride->id}/instapay/received")->assertOk()->assertJsonPath('data.status', 'confirmed');
        $this->actAsDriver()->getJson("/api/v1/rides/{$ride->id}/instapay/proof")->assertOk();
        $this->actAsRider()->getJson("/api/v1/rides/{$ride->id}/receipt")->assertJsonPath('data.instapay_status', 'confirmed');
    }

    public function test_outsider_cannot_see_or_touch_an_instapay_payment_or_its_proof(): void
    {
        $this->driver->update(['payout_phone' => '01012345678']);
        $ride = $this->ride('instapay', RideStatus::RideCompleted);
        $stranger = User::factory()->create();
        Sanctum::actingAs($stranger);
        $this->getJson("/api/v1/rides/{$ride->id}/instapay")->assertStatus(403);
        $this->getJson("/api/v1/rides/{$ride->id}/instapay/proof")->assertStatus(403);
        $this->postJson("/api/v1/rides/{$ride->id}/instapay/dispute", ['reason' => 'x y z'])->assertStatus(403);
    }

    public function test_dispute_goes_to_admin_queue_and_unpaid_outcome_creates_a_rider_fee(): void
    {
        $this->driver->update(['payout_phone' => '01012345678']);
        $ride = $this->ride('instapay', RideStatus::RideCompleted);
        $this->actAsRider()->postJson("/api/v1/rides/{$ride->id}/instapay/paid")->assertOk();
        $this->actAsDriver()->postJson("/api/v1/rides/{$ride->id}/instapay/dispute", ['reason' => 'Nothing arrived in my account'])
            ->assertOk()->assertJsonPath('data.status', 'disputed')->assertJsonPath('data.disputed_by', 'captain');

        $admin = User::factory()->create();
        $admin->roles()->attach(Role::findOrCreate('admin', 'web')->id);
        Sanctum::actingAs($admin);
        $list = $this->getJson('/api/v1/admin/instapay-disputes')->assertOk();
        $list->assertJsonCount(1, 'data')->assertJsonPath('data.0.signals.captain_disputes_30d', 1);
        $id = $list->json('data.0.id');

        $this->postJson("/api/v1/admin/instapay-disputes/{$id}/resolve", ['outcome' => 'unpaid', 'note' => 'No transfer in statement'])
            ->assertOk()->assertJsonPath('data.status', 'resolved_unpaid');
        $this->assertSame(1, RiderPenalty::where('ride_id', $ride->id)->where('reason', 'InstaPay fare unpaid')->count());
        // resolving twice does nothing more
        $this->postJson("/api/v1/admin/instapay-disputes/{$id}/resolve", ['outcome' => 'unpaid'])->assertStatus(409);
        $this->assertSame(1, RiderPenalty::where('ride_id', $ride->id)->count());

        // a non-admin cannot reach the queue
        $this->actAsRider()->getJson('/api/v1/admin/instapay-disputes')->assertStatus(403);
    }

    public function test_proof_must_be_an_image(): void
    {
        $this->driver->update(['payout_phone' => '01012345678']);
        $ride = $this->ride('instapay', RideStatus::RideCompleted);
        $this->actAsRider()->post("/api/v1/rides/{$ride->id}/instapay/paid", ['proof' => UploadedFile::fake()->create('x.php', 10, 'application/x-php')], ['Accept' => 'application/json'])->assertStatus(422);
    }
}
