<?php

namespace Tests\Feature;

use App\Models\DriverDebt;
use App\Models\DriverSettlement;
use App\Models\Notification;
use App\Models\Ride;
use App\Models\Setting;
use App\Models\User;
use App\Services\DriverDebtService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\Concerns\MakesRideActors;
use Tests\TestCase;

class DriverDebtLockTest extends TestCase
{
    use MakesRideActors, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeActors();
        $this->driver->update(['status' => 'approved', 'is_approved' => true, 'is_active' => true]);
        config(['driver.debt_limit' => 100.0]);
    }

    private function addDebt(float $amount): void
    {
        $ride = Ride::factory()->create(['rider_id' => $this->riderUser->id, 'driver_id' => $this->driver->id]);
        DriverDebt::create(['driver_id' => $this->driver->id, 'ride_id' => $ride->id, 'type' => 'commission', 'amount' => $amount]);
        app(DriverDebtService::class)->refreshDriverState($this->driver->fresh());
    }

    public function test_warning_sent_once_at_seventy_percent(): void
    {
        $this->addDebt(60);
        $this->assertEquals(0, Notification::where('type', 'debt_warning')->count());

        $this->addDebt(15);
        $this->addDebt(5);
        $this->assertEquals(1, Notification::where('type', 'debt_warning')->count());
        $this->assertTrue($this->driver->fresh()->is_online);
    }

    public function test_hitting_limit_forces_offline_and_blocks_going_online(): void
    {
        $this->addDebt(100);

        $this->assertFalse($this->driver->fresh()->is_online);
        $this->assertEquals(1, Notification::where('type', 'debt_locked')->count());

        $this->actAsDriver()->postJson('/api/v1/driver/toggle-online')
            ->assertStatus(403)->assertJsonPath('error_code', 'DEBT_LIMIT_REACHED');

        $this->actAsDriver()->getJson('/api/v1/driver/debt')
            ->assertOk()->assertJsonPath('data.locked', true);
    }

    public function test_limit_is_configurable_through_setting(): void
    {
        Setting::create(['key' => 'driver_debt_limit', 'value' => '1000', 'group' => 'finance', 'type' => 'decimal', 'description' => '']);
        $this->addDebt(500);
        $this->assertFalse(app(DriverDebtService::class)->isLocked($this->driver->id));
    }

    public function test_admin_approval_pays_debt_partially_and_unlocks(): void
    {
        $this->addDebt(100);
        $admin = User::factory()->create(['is_active' => true]);
        $admin->roles()->attach(Role::findOrCreate('admin')->id);

        $this->actAsDriver()->postJson('/api/v1/driver/settlements', [
            'amount' => 40, 'method' => 'instapay', 'reference' => 'IPN-1',
        ])->assertStatus(201);

        // same reference cannot be reused
        $this->actAsDriver()->postJson('/api/v1/driver/settlements', [
            'amount' => 10, 'method' => 'instapay', 'reference' => 'IPN-1',
        ])->assertStatus(422);

        $settlement = DriverSettlement::first();
        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/admin/settlements/{$settlement->id}/approve")->assertOk();

        $this->assertEquals(60.0, app(DriverDebtService::class)->getTotalOutstanding($this->driver->id));
        $this->assertNull($this->driver->fresh()->debt_locked_at);
        $this->assertEquals(1, Notification::where('type', 'debt_unlocked')->count());

        $this->actAsDriver()->postJson('/api/v1/driver/toggle-online')->assertOk();
    }
}
