<?php

namespace Tests\Feature;

use App\Enums\RideStatus;
use App\Models\DriverDebt;
use App\Models\Ride;
use App\Models\Wallet;
use App\Services\RideService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesRideActors;
use Tests\TestCase;

class LaunchPaymentsTest extends TestCase
{
    use RefreshDatabase, MakesRideActors;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeActors();
    }

    public function test_wallet_topup_is_closed_by_default(): void
    {
        config(['payments.wallet_enabled' => false]);

        $this->actAsRider()->postJson('/api/v1/payments/wallet/fund', ['amount' => 1000])->assertStatus(403);

        $this->assertEquals(0, (float) Wallet::where('user_id', $this->riderUser->id)->value('balance'));
    }

    public function test_wallet_payment_method_rejected_when_wallet_disabled(): void
    {
        config(['payments.wallet_enabled' => false]);

        $this->actAsRider()->postJson('/api/v1/rides', [
            'pickup_latitude' => 30.05, 'pickup_longitude' => 31.23, 'pickup_address' => 'A',
            'destination_latitude' => 30.06, 'destination_longitude' => 31.24, 'destination_address' => 'B',
            'vehicle_type_id' => $this->vehicleType->id,
            'payment_method' => 'wallet',
        ])->assertStatus(422);
    }

    public function test_instapay_and_cash_ride_create_commission_debt(): void
    {
        foreach (['cash', 'instapay'] as $method) {
            $ride = Ride::factory()->create([
                'rider_id' => $this->riderUser->id,
                'driver_id' => $this->driver->id,
                'vehicle_type_id' => $this->vehicleType->id,
                'vehicle_id' => $this->vehicle->id,
                'status' => RideStatus::RideStarted,
                'started_at' => now(),
                'estimated_distance' => 10,
                'estimated_duration' => 20,
                'payment_method' => $method,
            ]);

            app(RideService::class)->completeRide($ride->id, 10, 20);

            $this->assertDatabaseHas('driver_debts', ['ride_id' => $ride->id, 'type' => 'commission']);
        }

        $this->assertEquals(2, DriverDebt::where('type', 'commission')->count());
    }
}
