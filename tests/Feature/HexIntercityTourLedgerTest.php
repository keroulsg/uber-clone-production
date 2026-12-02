<?php

namespace Tests\Feature;

use App\Enums\RideStatus;
use App\Models\DriverDebt;
use App\Models\HexSurgeOverride;
use App\Models\IntercityBooking;
use App\Models\IntercityRoute;
use App\Models\IntercityTrip;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Ride;
use App\Models\ServiceArea;
use App\Models\User;
use App\Services\Hex\HexGrid;
use App\Services\Hex\HexSurgeService;
use App\Services\LedgerPostingService;
use Database\Seeders\ServiceAreaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\Concerns\MakesRideActors;
use Tests\TestCase;

class HexIntercityTourLedgerTest extends TestCase
{
    use MakesRideActors, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->makeActors();
        $this->seed(ServiceAreaSeeder::class);
    }

    private function admin(): void
    {
        $a = User::factory()->create();
        $a->roles()->attach(Role::findOrCreate('admin')->id);
        Sanctum::actingAs($a);
    }

    // ---------- hex ----------
    public function test_hex_cell_is_stable_and_centre_maps_back_to_same_cell(): void
    {
        $g = new HexGrid(1.0);
        $c = $g->cell(30.0444, 31.2357);
        $this->assertSame($c, $g->cell(30.0444, 31.2357));
        [$lat, $lng] = $g->center($c);
        $this->assertSame($c, $g->cell($lat, $lng));
        $this->assertCount(6, $g->boundary($c));
        $this->assertCount(1 + 6 + 12, $g->disk($c, 2));
        $this->assertNotSame($c, $g->cell(30.0444, 31.30)); // ~6 km east is a different hex
    }

    public function test_demand_over_supply_raises_surge_and_quote_uses_it_capped(): void
    {
        for ($i = 0; $i < 4; $i++) {
            Ride::factory()->create(['status' => RideStatus::SearchingDriver, 'pickup_latitude' => 30.0600, 'pickup_longitude' => 31.2400]);
        }
        $this->actAsRider();
        $r = $this->getJson('/api/v1/surge/at?latitude=30.06&longitude=31.24')->assertOk()->json('data');
        $this->assertTrue($r['is_surge']);
        $this->assertGreaterThan(1.0, $r['multiplier']);
        $this->assertLessThanOrEqual(3.0, $r['multiplier']);
        $far = $this->getJson('/api/v1/surge/at?latitude=29.95&longitude=31.5')->json('data');
        $this->assertFalse($far['is_surge']);
        $this->getJson('/api/v1/surge/hexes?latitude=30.06&longitude=31.24')->assertOk()->assertJsonPath('data.0.multiplier', $r['multiplier']);
    }

    public function test_admin_override_applies_and_riders_cannot_set_it(): void
    {
        $this->actAsRider()->postJson('/api/v1/admin/hex-zones/override', ['latitude' => 30.06, 'longitude' => 31.24, 'multiplier' => 2])->assertStatus(403);
        $this->admin();
        $this->postJson('/api/v1/admin/hex-zones/override', ['latitude' => 30.06, 'longitude' => 31.24, 'multiplier' => 2, 'minutes' => 30])->assertStatus(201);
        $this->postJson('/api/v1/admin/hex-zones/override', ['latitude' => 30.06, 'longitude' => 31.24, 'multiplier' => 9])->assertStatus(422);
        $this->assertEquals(2.0, app(HexSurgeService::class)->multiplierAt(30.06, 31.24));
        $this->getJson('/api/v1/admin/hex-zones')->assertOk()->assertJsonPath('data.0.override', 2);
        HexSurgeOverride::query()->update(['expires_at' => now()->subMinute()]);
        $this->assertEquals(1.0, app(HexSurgeService::class)->multiplierAt(30.06, 31.24));
    }

    public function test_nearby_drivers_uses_hex_search(): void
    {
        $this->actAsRider()->getJson('/api/v1/rides/nearby-drivers?latitude=30.061&longitude=31.241')->assertOk()->assertJsonCount(1, 'data');
    }

    // ---------- intercity trips ----------
    private function trip(array $o = []): IntercityTrip
    {
        $route = IntercityRoute::create([
            'origin_area_id' => ServiceArea::where('slug', 'cairo')->value('id'), 'destination_name' => 'Alexandria',
            'destination_latitude' => 31.2, 'destination_longitude' => 29.9, 'vehicle_type_id' => $this->vehicleType->id, 'price' => 650,
        ]);

        return IntercityTrip::create($o + [
            'intercity_route_id' => $route->id, 'driver_id' => $this->driver->id, 'departs_at' => now()->addDays(1),
            'seats_total' => 3, 'price_per_seat' => 200, 'parcel_slots' => 1, 'parcel_price' => 80,
        ]);
    }

    public function test_seat_booking_never_oversells_and_cancel_returns_the_seat(): void
    {
        $t = $this->trip();
        $this->actAsRider();
        $b = $this->postJson("/api/v1/intercity/trips/{$t->id}/book", ['kind' => 'seat', 'seats' => 2, 'payment_method' => 'cash'])->assertStatus(201)->json('data');
        $this->assertEquals(400, $b['price']);
        $this->postJson("/api/v1/intercity/trips/{$t->id}/book", ['kind' => 'seat', 'seats' => 2, 'payment_method' => 'cash'])->assertStatus(409)->assertJsonPath('code', 'NO_SEATS');
        $this->assertEquals(2, $t->fresh()->seats_booked);
        $this->postJson("/api/v1/intercity/trips/{$t->id}/book", ['kind' => 'seat', 'seats' => 1, 'payment_method' => 'cash'])->assertStatus(201);
        $this->assertEquals(3, $t->fresh()->seats_booked);
        $this->postJson("/api/v1/intercity/bookings/{$b['id']}/cancel")->assertOk();
        $this->assertEquals(1, $t->fresh()->seats_booked);
        $this->postJson("/api/v1/intercity/bookings/{$b['id']}/cancel")->assertStatus(422);
        $this->getJson('/api/v1/intercity/trips')->assertOk()->assertJsonPath('data.0.seats_left', 2);
    }

    public function test_instapay_booking_refused_when_captain_has_no_number(): void
    {
        $t = $this->trip();
        $this->actAsRider()->postJson("/api/v1/intercity/trips/{$t->id}/book", ['kind' => 'seat', 'payment_method' => 'instapay'])->assertStatus(422)->assertJsonPath('code', 'INSTAPAY_NUMBER_MISSING');
        $this->assertEquals(0, $t->fresh()->seats_booked);
    }

    public function test_instapay_booking_shows_captain_number_and_late_cancel_is_refused(): void
    {
        $this->driver->update(['payout_phone' => '01012345678']);
        $t = $this->trip(['departs_at' => now()->addHour()]);
        $this->actAsRider();
        $b = $this->postJson("/api/v1/intercity/trips/{$t->id}/book", ['kind' => 'seat', 'payment_method' => 'instapay'])->assertStatus(201)->json('data');
        $this->assertSame('01012345678', $b['instapay_number']);
        $this->postJson("/api/v1/intercity/bookings/{$b['id']}/cancel")->assertStatus(422)->assertJsonPath('code', 'TOO_LATE');
    }

    public function test_parcel_needs_receiver_and_has_its_own_capacity(): void
    {
        $t = $this->trip();
        $this->actAsRider();
        $this->postJson("/api/v1/intercity/trips/{$t->id}/book", ['kind' => 'parcel', 'payment_method' => 'cash'])->assertStatus(422);
        $p = ['kind' => 'parcel', 'payment_method' => 'cash', 'receiver_name' => 'Omar', 'receiver_phone' => '01099999999', 'parcel_description' => 'Documents'];
        $this->postJson("/api/v1/intercity/trips/{$t->id}/book", $p)->assertStatus(201)->assertJsonPath('data.price', 80);
        $this->postJson("/api/v1/intercity/trips/{$t->id}/book", $p)->assertStatus(409)->assertJsonPath('code', 'NO_PARCEL_SPACE');
        $this->assertEquals(0, $t->fresh()->seats_booked);
    }

    public function test_driver_creates_cancels_and_completes_trips(): void
    {
        $route = $this->trip()->route;
        $body = ['intercity_route_id' => $route->id, 'departs_at' => now()->addDays(2)->toIso8601String(), 'seats_total' => 3, 'price_per_seat' => 200];
        $this->actAsDriver()->postJson('/api/v1/driver/intercity-trips', $body)->assertStatus(422); // not opted in
        $this->driver->update(['accepts_intercity' => true]);
        $this->postJson('/api/v1/driver/intercity-trips', array_merge($body, ['price_per_seat' => 900]))->assertStatus(422); // above whole-car price
        $id = $this->postJson('/api/v1/driver/intercity-trips', $body)->assertStatus(201)->json('data.id');
        $this->actAsRider()->postJson("/api/v1/intercity/trips/{$id}/book", ['kind' => 'seat', 'payment_method' => 'cash'])->assertStatus(201);
        $this->actAsDriver()->postJson("/api/v1/driver/intercity-trips/{$id}/cancel")->assertOk();
        $this->assertEquals('cancelled', IntercityBooking::first()->status);
        $this->actAsRider()->postJson("/api/v1/intercity/trips/{$id}/book", ['kind' => 'seat', 'payment_method' => 'cash'])->assertStatus(404);
    }

    // ---------- tours ----------
    public function test_tour_packages_price_server_side_with_advance_rule(): void
    {
        $this->admin();
        $id = $this->postJson('/api/v1/admin/tour-packages', [
            'name' => 'Pyramids VIP', 'type' => 'hourly', 'vehicle_type_id' => $this->vehicleType->id, 'price_per_hour' => 300, 'min_hours' => 3, 'min_advance_hours' => 12,
        ])->assertStatus(201)->json('data.id');
        $this->postJson('/api/v1/admin/tour-packages', ['name' => 'x', 'type' => 'hourly', 'vehicle_type_id' => $this->vehicleType->id])->assertStatus(422);
        $this->actAsRider();
        $this->getJson('/api/v1/tours/packages')->assertJsonCount(1, 'data');
        $b = ['tour_package_id' => $id, 'passengers' => 2, 'pickup_address' => 'Hotel', 'payment_method' => 'cash', 'hours' => 4];
        $this->postJson('/api/v1/tours/bookings', $b + ['starts_at' => now()->addHours(2)->toIso8601String()])->assertStatus(422)->assertJsonPath('code', 'TOO_SOON');
        $this->postJson('/api/v1/tours/bookings', array_merge($b, ['starts_at' => now()->addDay()->toIso8601String(), 'hours' => 1]))->assertStatus(422);
        $bid = $this->postJson('/api/v1/tours/bookings', $b + ['starts_at' => now()->addDay()->toIso8601String(), 'price' => 1])->assertStatus(201)->assertJsonPath('data.price', 1200)->json('data.id');
        $this->admin();
        $this->postJson("/api/v1/admin/tour-bookings/{$bid}/assign", ['driver_id' => $this->driver->id])->assertOk()->assertJsonPath('data.status', 'confirmed');
        $this->actAsDriver()->getJson('/api/v1/driver/tour-bookings')->assertJsonCount(1, 'data');
        $this->actAsRider()->postJson("/api/v1/tours/bookings/{$bid}/cancel")->assertOk();
    }

    // ---------- ledger ----------
    public function test_journal_balances_is_idempotent_and_immutable(): void
    {
        $svc = app(LedgerPostingService::class);
        $lines = [
            ['account' => 'cash_with_drivers', 'type' => 'asset', 'debit' => '100.00'],
            ['account' => 'driver_payable', 'type' => 'liability', 'credit' => '80.00'],
            ['account' => 'platform_commission', 'type' => 'revenue', 'credit' => '20.00'],
        ];
        $e = $svc->post('ride-1', 'Ride 1 cash', $lines, 'ride', 1);
        $this->assertSame($e->id, $svc->post('ride-1', 'Ride 1 cash', $lines)->id);
        $this->assertEquals(3, JournalLine::count());
        $tb = $svc->trialBalance();
        $this->assertTrue($tb['balanced']);
        $this->assertEquals(100, $tb['total_debit']);
        try {
            $svc->post('bad', 'x', [['account' => 'a', 'type' => 'asset', 'debit' => '10'], ['account' => 'b', 'type' => 'revenue', 'credit' => '9']]);
            $this->fail('unbalanced entry accepted');
        } catch (\InvalidArgumentException) {
        }
        $this->assertEquals(1, JournalEntry::count());
        $this->expectException(\LogicException::class);
        JournalLine::first()->update(['debit' => 1]);
    }

    public function test_completing_a_departure_books_commission_debt_and_journal(): void
    {
        $this->driver->update(['payout_phone' => '01012345678']);
        $t = $this->trip();
        $this->actAsRider()->postJson("/api/v1/intercity/trips/{$t->id}/book", ['kind' => 'seat', 'seats' => 2, 'payment_method' => 'cash'])->assertStatus(201);
        $this->actAsDriver()->postJson("/api/v1/driver/intercity-trips/{$t->id}/complete")->assertOk();
        $this->assertEquals(40, (float) DriverDebt::where('driver_id', $this->driver->id)->where('type', 'commission')->sum('amount')); // 10% of 400
        $this->assertTrue(app(LedgerPostingService::class)->trialBalance()['balanced']);
        $this->assertEquals('completed', IntercityBooking::first()->status);
    }
}
