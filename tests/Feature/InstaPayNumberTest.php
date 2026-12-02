<?php

namespace Tests\Feature;

use App\Enums\RideStatus;
use App\Models\Ride;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
