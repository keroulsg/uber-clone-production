<?php

namespace Tests\Feature;

use App\Enums\RideStatus;
use App\Models\LedgerEntry;
use App\Models\Ride;
use App\Models\Rider;
use App\Models\User;
use App\Services\RideService;
use Database\Seeders\ServiceAreaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\MakesRideActors;
use Tests\TestCase;

class IntegrityHardeningTest extends TestCase
{
    use MakesRideActors, RefreshDatabase;

    public function test_ledger_entries_cannot_be_edited_or_deleted(): void
    {
        $u = User::factory()->create();
        $e = LedgerEntry::create(['user_id' => $u->id, 'type' => 'credit', 'amount' => 10, 'balance_before' => 0, 'balance_after' => 10, 'description' => 'x']);
        try {
            $e->update(['amount' => 999]);
            $this->fail('update allowed');
        } catch (\LogicException $ex) {
            $this->assertStringContainsString('immutable', $ex->getMessage());
        }
        $this->expectException(\LogicException::class);
        $e->delete();
    }

    public function test_tokens_expire_after_the_configured_time(): void
    {
        $u = User::factory()->create(['password' => bcrypt('password123')]);
        $token = $this->postJson('/api/v1/auth/login', ['email' => $u->email, 'password' => 'password123'])->assertOk()->json('data.token');
        $this->withToken($token)->getJson('/api/v1/auth/user')->assertOk();
        $this->travel(config('sanctum.expiration') + 5)->minutes();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/auth/user')->assertStatus(401);
    }

    public function test_every_booking_freezes_the_quote(): void
    {
        Queue::fake();
        $this->makeActors();
        $this->seed(ServiceAreaSeeder::class);
        $this->actAsRider()->postJson('/api/v1/rides', [
            'pickup_latitude' => 30.06, 'pickup_longitude' => 31.24, 'pickup_address' => 'Zamalek',
            'destination_latitude' => 30.0131, 'destination_longitude' => 31.2089, 'destination_address' => 'Giza',
            'vehicle_type_id' => $this->vehicleType->id, 'payment_method' => 'cash',
        ])->assertStatus(201);
        $snap = Ride::first()->pricing_snapshot;
        $this->assertEquals('metered', $snap['kind']);
        $this->assertEquals((float) Ride::first()->agreed_fare, (float) $snap['breakdown']['total_fare']);
        $this->assertEquals(5, (float) $snap['vehicle_type']['per_km_rate']);
        $this->assertArrayHasKey('surge_multiplier', $snap);
    }

    public function test_rider_gets_a_receipt_only_for_own_finished_trips(): void
    {
        $this->makeActors();
        $ride = Ride::factory()->create(['rider_id' => $this->riderUser->id, 'driver_id' => $this->driver->id, 'vehicle_type_id' => $this->vehicleType->id,
            'vehicle_id' => $this->vehicle->id, 'status' => RideStatus::RideStarted, 'payment_method' => 'cash', 'agreed_fare' => 64,
            'estimated_distance' => 4, 'estimated_duration' => 9]);
        $this->actAsRider()->getJson("/api/v1/rides/{$ride->id}/receipt")->assertStatus(422);
        app(RideService::class)->completeRide($ride->id, 4, 9);
        $this->getJson("/api/v1/rides/{$ride->id}/receipt")->assertOk()->assertJsonPath('data.total', 64)->assertJsonPath('data.receipt_no', $ride->booking_id);
        $this->assertArrayNotHasKey('commission', $this->getJson("/api/v1/rides/{$ride->id}/receipt")->json('data'));
        $other = Rider::factory()->create();
        Sanctum::actingAs(User::find($other->user_id));
        $this->getJson("/api/v1/rides/{$ride->id}/receipt")->assertStatus(404);
    }
}
