<?php

namespace Tests\Feature;

use App\Models\LedgerEntry;
use App\Models\Ride;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\MakesRideActors;
use Tests\TestCase;

class IntegrityHardeningTest extends TestCase
{
    use RefreshDatabase, MakesRideActors;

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
        $this->seed(\Database\Seeders\ServiceAreaSeeder::class);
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
}
