<?php

namespace Tests\Feature;

use App\Enums\RideStatus;
use App\Models\Driver;
use App\Models\JournalEntry;
use App\Models\Notification;
use App\Models\Ride;
use App\Models\RiderPenalty;
use App\Models\User;
use App\Models\Vehicle;
use App\Repositories\DriverRepository;
use App\Services\LedgerPostingService;
use App\Services\PaymentService;
use App\Services\RideService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\Concerns\MakesRideActors;
use Tests\TestCase;

class LaunchOpsTest extends TestCase
{
    use MakesRideActors, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->makeActors();
    }

    private function ride(array $o = []): Ride
    {
        return Ride::factory()->create($o + [
            'rider_id' => $this->riderUser->id, 'vehicle_type_id' => $this->vehicleType->id,
            'pickup_latitude' => 30.06, 'pickup_longitude' => 31.24, 'status' => RideStatus::SearchingDriver, 'payment_method' => 'cash',
        ]);
    }

    public function test_accepting_a_ride_attaches_the_captains_car_of_the_requested_class(): void
    {
        $r = app(RideService::class)->acceptRide($this->ride(), $this->driver->id);
        $this->assertEquals($this->vehicle->id, $r->vehicle_id);
    }

    public function test_no_wallet_launch_late_cancel_records_fee_instead_of_blocking(): void
    {
        config(['payments.wallet_enabled' => false]);
        $r = $this->ride(['driver_id' => $this->driver->id, 'status' => RideStatus::DriverAssigned]);
        $this->vehicleType->update(['cancellation_fee' => 15]);
        $this->actAsRider()->postJson("/api/v1/rides/{$r->id}/cancel", ['cancellation_reason' => 'changed my mind'])->assertOk();
        $this->assertEquals(RideStatus::Cancelled, $r->fresh()->status);
        $p = RiderPenalty::first();
        $this->assertEquals(15, (float) $p->amount);
        $this->getJson('/api/v1/penalties/me')->assertJsonPath('data.owed', 15);
        // admin collects it
        $a = User::factory()->create();
        $a->roles()->attach(Role::findOrCreate('admin')->id);
        Sanctum::actingAs($a);
        $this->postJson("/api/v1/admin/rider-penalties/{$p->id}/settle", ['status' => 'collected'])->assertOk();
        $this->postJson("/api/v1/admin/rider-penalties/{$p->id}/settle", ['status' => 'waived'])->assertStatus(422);
    }

    public function test_document_expiry_reminders_are_sent_once_per_stage(): void
    {
        $this->actAsDriver()->postJson('/api/v1/driver/documents/expiry', ['license_expires_at' => now()->addDays(20)->toDateString(), 'insurance_expires_at' => now()->subDay()->toDateString()])
            ->assertOk()->assertJsonPath('data.license_days_left', 20);
        $this->artisan('drivers:expiry-reminders')->expectsOutput('Sent 2 document reminder(s).')->assertSuccessful();
        $this->artisan('drivers:expiry-reminders')->expectsOutput('Sent 0 document reminder(s).')->assertSuccessful();
        $this->assertEquals(2, Notification::where('type', 'document_expiry')->where('notifiable_id', $this->driverUser->id)->count());
        $this->travel(15)->days();
        $this->artisan('drivers:expiry-reminders')->expectsOutput('Sent 1 document reminder(s).')->assertSuccessful();
        $this->getJson('/api/v1/driver/documents/expiry')->assertOk();
    }

    public function test_completed_cash_ride_posts_a_balanced_journal_once(): void
    {
        $ride = $this->ride(['driver_id' => $this->driver->id, 'status' => RideStatus::RideStarted, 'agreed_fare' => 100]);
        $svc = app(PaymentService::class);
        $svc->processPayment($ride->fresh(), 5, 10);
        $svc->processPayment($ride->fresh(), 5, 10); // retry must not double-post
        $tb = app(LedgerPostingService::class)->trialBalance();
        $this->assertTrue($tb['balanced']);
        $held = collect($tb['accounts'])->firstWhere('code', "cash_held_by_driver:{$this->driverUser->id}");
        $this->assertEquals(100, $held['debit']);
        $this->assertEquals(90, $held['credit']); // captain keeps 90, owes the 10 commission
        $this->assertEquals(4, JournalEntry::count() * 2);
    }

    public function test_hex_dispatch_orders_by_ring_and_keeps_far_captains_as_fallback(): void
    {
        $near = $this->driver;
        $far = Driver::factory()->create(['user_id' => User::factory()->create()->id, 'latitude' => 30.20, 'longitude' => 31.40, 'is_online' => true, 'is_approved' => true, 'is_verified' => true, 'is_active' => true, 'status' => 'approved']);
        Vehicle::factory()->create(['driver_id' => $far->id, 'vehicle_type_id' => $this->vehicleType->id, 'vehicle_class' => 'basic', 'is_active' => true, 'status' => 'active']);
        $list = app(DriverRepository::class)->findEligibleForRide(30.0601, 31.2401, $this->vehicleType->id);
        $this->assertEquals([$near->id, $far->id], $list->pluck('id')->all());
    }
}
