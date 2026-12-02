<?php

namespace Tests\Feature;

use App\Enums\RideStatus;
use App\Models\AuditLog;
use App\Models\BonusRule;
use App\Models\DriverBonusAward;
use App\Models\DriverDebt;
use App\Models\JournalEntry;
use App\Models\LoyaltyPoint;
use App\Models\Notification;
use App\Models\Ride;
use App\Models\Rider;
use App\Models\Setting;
use App\Models\User;
use App\Services\DriverDebtService;
use App\Services\Loyalty\BonusService;
use App\Services\Loyalty\LoyaltyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\Concerns\MakesRideActors;
use Tests\TestCase;

class LoyaltyAndBonusTest extends TestCase
{
    use MakesRideActors, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeActors();
        $this->driver->update(['average_rating' => 4.9, 'acceptance_rate' => 95]);
    }

    private function enable(): void
    {
        Setting::updateOrCreate(['key' => 'loyalty_config'], ['value' => json_encode(['programs_enabled' => true]), 'group' => 'loyalty', 'type' => 'json']);
    }

    private function trip(?User $rider = null, array $over = []): Ride
    {
        if (! $rider) {
            $rider = User::factory()->create();
            Rider::factory()->create(['user_id' => $rider->id]);
        }

        return Ride::factory()->create(array_merge([
            'rider_id' => $rider->id, 'driver_id' => $this->driver->id, 'vehicle_type_id' => $this->vehicleType->id,
            'vehicle_id' => $this->vehicle->id, 'status' => RideStatus::RideCompleted, 'payment_method' => 'cash',
            'agreed_fare' => 80, 'actual_distance' => 5.0, 'actual_duration' => 15, 'completed_at' => now(), 'picked_up_at' => now()->subMinutes(15),
        ], $over));
    }

    private function dailyRule(): BonusRule
    {
        BonusRule::query()->update(['is_active' => false]);

        $rule = BonusRule::where('name', 'Daily 8 trips')->firstOrFail();
        $rule->update(['is_active' => true]);

        return $rule;
    }

    public function test_bonus_is_paid_once_as_commission_credit_and_journal_entry(): void
    {
        $this->enable();
        $this->dailyRule();
        DriverDebt::create(['driver_id' => $this->driver->id, 'type' => 'commission', 'amount' => 100]);
        for ($i = 0; $i < 8; $i++) {
            $this->trip();
        }
        $svc = app(BonusService::class);
        $this->assertSame(1, $svc->evaluate($this->driver));
        $this->assertSame(0, $svc->evaluate($this->driver), 'no double award');
        $this->assertSame(1, DriverBonusAward::count());
        $this->assertEquals(60.0, app(DriverDebtService::class)->getTotalOutstanding($this->driver->id));
        $this->assertTrue(JournalEntry::where('description', 'like', 'Trip bonus%')->exists());
        $this->assertTrue(Notification::where('type', 'bonus_earned')->exists());
    }

    public function test_nothing_is_awarded_while_programs_are_off(): void
    {
        $this->dailyRule();
        for ($i = 0; $i < 8; $i++) {
            $this->trip();
        }
        $this->assertSame(0, app(BonusService::class)->evaluate($this->driver));
        $this->assertSame(0, DriverBonusAward::count());
    }

    public function test_cancelled_short_self_booked_and_farmed_trips_do_not_count(): void
    {
        $this->enable();
        $this->dailyRule();
        for ($i = 0; $i < 3; $i++) {
            $this->trip();
        }
        $this->trip(null, ['status' => RideStatus::Cancelled]);
        $this->trip(null, ['actual_distance' => 0.3]);
        $this->trip(null, ['actual_duration' => 1]);
        $this->trip($this->driverUser); // captain booked his own ride
        $farmer = User::factory()->create();
        Rider::factory()->create(['user_id' => $farmer->id]);
        for ($i = 0; $i < 5; $i++) {
            $this->trip($farmer); // same pair: only 2 count per day
        }
        $p = collect(app(BonusService::class)->progress($this->driver))->firstWhere('name', 'Daily 8 trips');
        $this->assertSame(5, $p['current']);
    }

    public function test_low_rating_blocks_the_award(): void
    {
        $this->enable();
        $this->dailyRule();
        $this->driver->update(['average_rating' => 3.9]);
        for ($i = 0; $i < 8; $i++) {
            $this->trip();
        }
        $this->assertSame(0, app(BonusService::class)->evaluate($this->driver->fresh()));
        $p = collect(app(BonusService::class)->progress($this->driver->fresh()))->firstWhere('name', 'Daily 8 trips');
        $this->assertContains('rating_too_low', $p['blocked_by']);
    }

    public function test_points_are_earned_once_per_trip_and_are_immutable(): void
    {
        $ride = $this->trip($this->riderUser);
        $svc = app(LoyaltyService::class);
        $svc->onRideCompleted($ride);
        $svc->onRideCompleted($ride);
        $this->assertSame(8, $svc->riderBalance($this->riderUser->id)); // 80 EGP -> 8 points
        $this->assertSame(1, LoyaltyPoint::where('role', 'captain')->count());
        $this->expectException(\LogicException::class);
        LoyaltyPoint::first()->update(['points' => 999]);
    }

    public function test_expired_points_are_written_off_once(): void
    {
        LoyaltyPoint::create(['user_id' => $this->riderUser->id, 'role' => 'rider', 'points' => 50, 'kind' => 'earn', 'idempotency_key' => 'x1', 'expires_at' => now()->subDay()]);
        $svc = app(LoyaltyService::class);
        $this->assertSame(1, $svc->expirePoints());
        $this->assertSame(0, $svc->expirePoints());
        $this->assertSame(0, $svc->riderBalance($this->riderUser->id));
    }

    public function test_gold_rider_gets_a_capped_platform_funded_discount_and_the_captain_is_credited(): void
    {
        $this->enable();
        LoyaltyPoint::create(['user_id' => $this->riderUser->id, 'role' => 'rider', 'points' => 700, 'kind' => 'earn', 'idempotency_key' => 'seed', 'expires_at' => now()->addYear()]);
        $ride = $this->trip($this->riderUser, ['agreed_fare' => 400, 'payment_method' => 'instapay']);
        $this->assertEquals(5.0, (float) $ride->fresh()->loyalty_discount_pct);
        $this->assertSame(15.0, LoyaltyService::discountFor($ride->fresh())); // 5% of 400 = 20, capped at 15

        $this->driver->update(['payout_phone' => '01012345678']);
        $this->actAsRider()->getJson("/api/v1/rides/{$ride->id}/instapay")->assertOk()->assertJsonPath('data.amount', 385);

        app(LoyaltyService::class)->onRideCompleted($ride);
        app(LoyaltyService::class)->onRideCompleted($ride);
        $this->assertSame(1, DriverDebt::where('type', 'loyalty_discount_credit')->count());
        $this->assertEquals(-15.0, (float) DriverDebt::where('type', 'loyalty_discount_credit')->value('amount'));
        $this->assertSame(1, JournalEntry::where('idempotency_key', "loyalty-discount-{$ride->id}")->count());
    }

    public function test_captain_tier_cuts_commission_and_is_off_while_programs_are_disabled(): void
    {
        $svc = app(LoyaltyService::class);
        for ($i = 0; $i < 60; $i++) {
            $this->trip();
        }
        $this->assertSame(0.0, $svc->commissionReductionPct($this->driver));
        $this->enable();
        $this->assertSame(1.0, $svc->commissionReductionPct($this->driver->fresh())); // silver: 60 trips, rating 4.9
    }

    public function test_admin_manages_rules_and_non_admin_cannot(): void
    {
        $this->actAsRider()->getJson('/api/v1/admin/bonus-rules')->assertStatus(403);
        $this->actAsRider()->putJson('/api/v1/admin/loyalty/config', ['programs_enabled' => true])->assertStatus(403);

        $admin = User::factory()->create();
        $admin->roles()->attach(Role::findOrCreate('admin', 'web')->id);
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/admin/bonus-rules', ['name' => 'x', 'period' => 'daily', 'target_trips' => 3, 'reward_amount' => 20, 'peak_start' => '17:00'])->assertStatus(422);
        $id = $this->postJson('/api/v1/admin/bonus-rules', ['name' => 'Peak 3', 'period' => 'daily', 'target_trips' => 3, 'reward_amount' => 20, 'peak_start' => '17:00', 'peak_end' => '20:00'])->assertStatus(201)->json('data.id');
        $this->putJson("/api/v1/admin/bonus-rules/{$id}", ['is_active' => true])->assertOk();
        $this->putJson('/api/v1/admin/loyalty/config', ['captain' => ['tiers' => [['name' => 'x', 'min_trips' => 1, 'min_rating' => 0, 'min_acceptance' => 0, 'commission_reduction_pct' => 50]]]])->assertStatus(422);
        $this->putJson('/api/v1/admin/loyalty/config', ['programs_enabled' => true])->assertOk()->assertJsonPath('data.programs_enabled', true);
        $this->assertTrue(AuditLog::where('event', 'loyalty_config_updated')->exists());
    }

    public function test_captain_sees_progress_and_history(): void
    {
        $this->enable();
        $this->dailyRule();
        for ($i = 0; $i < 3; $i++) {
            $this->trip();
        }
        $this->actAsDriver()->getJson('/api/v1/driver/bonuses/progress')->assertOk()->assertJsonPath('data.rules.0.current', 3)->assertJsonPath('data.next.target', 8);
        $this->actAsDriver()->getJson('/api/v1/driver/bonuses/history')->assertOk();
        $this->actAsDriver()->getJson('/api/v1/driver/loyalty')->assertOk()->assertJsonPath('data.tier.name', 'bronze');
        $this->actAsRider()->getJson('/api/v1/loyalty/me')->assertOk()->assertJsonPath('data.tier.name', 'bronze');
    }
}
