<?php

namespace Tests\Feature;

use App\Enums\RideStatus;
use App\Models\Ride;
use App\Models\Rider;
use App\Models\Setting;
use App\Models\User;
use App\Services\Loyalty\LoyaltyService;
use App\Services\Loyalty\RankService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\MakesRideActors;
use Tests\TestCase;

/**
 * The six ranks per side, with the thresholds the owner set.
 *
 * Ranks are lifetime and identity-only: they are decided by completed trips and
 * never take anything off the point tier that owns the discounts.
 */
class RanksTest extends TestCase
{
    use MakesRideActors, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeActors();
        $this->driver->update(['average_rating' => 4.9, 'acceptance_rate' => 95]);
    }

    private function rider(): User
    {
        $user = User::factory()->create();
        Rider::factory()->create(['user_id' => $user->id]);

        return $user;
    }

    private function trips(User $rider, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            Ride::factory()->create([
                'rider_id' => $rider->id, 'driver_id' => $this->driver->id,
                'vehicle_type_id' => $this->vehicleType->id, 'vehicle_id' => $this->vehicle->id,
                'status' => RideStatus::RideCompleted, 'payment_method' => 'cash',
                'agreed_fare' => 80, 'actual_distance' => 5.0, 'actual_duration' => 15,
                'completed_at' => now(), 'picked_up_at' => now()->subMinutes(15),
            ]);
        }
    }

    public function test_the_rider_ladder_is_the_board_ladder(): void
    {
        $ranks = config('loyalty.rider.ranks');

        $this->assertSame(['mosafer', 'andy', 'bek', 'pasha', 'saheb_seraya', 'khedive'], array_column($ranks, 'code'));
        $this->assertSame([0, 5, 20, 50, 120, 250], array_map('intval', array_column($ranks, 'min_trips')));
        // Trips are the only gate: the app shows no referral condition, so the server checks none.
        $this->assertSame([0, 0, 0, 0, 0, 0], array_map('intval', array_column($ranks, 'min_referrals')));
    }

    public function test_the_captain_ladder_is_the_board_ladder(): void
    {
        $ranks = config('loyalty.captain.ranks');

        $this->assertSame(['arabgy', 'hantourgy', 'moallem_tafa', 'sheikh_hanatra', 'diwan', 'khedive'], array_column($ranks, 'code'));
        $this->assertSame([0, 1000, 2000, 4000, 7000, 10000], array_map('intval', array_column($ranks, 'min_trips')));
        $this->assertSame([0, 0, 0, 0, 0, 0], array_map('intval', array_column($ranks, 'min_rating')));
        $this->assertSame('الخديوي', end($ranks)['name_ar']);
    }

    public function test_a_new_rider_starts_on_the_first_rung(): void
    {
        $rider = $this->rider();
        $rank = app(RankService::class)->riderRank($rider->id);

        // The first rung asks for zero trips, so it is reached, not a placeholder.
        $this->assertSame('mosafer', $rank['code']);
        $this->assertSame(0, $rank['trips']);
        $this->assertTrue($rank['reached']);
        $this->assertSame('andy', $rank['next']['code']);
        $this->assertSame(5, $rank['remaining_trips']);
    }

    public function test_the_rider_rank_climbs_with_lifetime_trips(): void
    {
        $rider = $this->rider();
        $this->trips($rider, 5);
        $this->assertSame('andy', app(RankService::class)->riderRank($rider->id)['code']);

        $this->trips($rider, 15); // 20 in total
        $rank = app(RankService::class)->riderRank($rider->id);
        // 20 trips is exactly Bek: no referral gate on top of it.
        $this->assertSame('bek', $rank['code']);
        $this->assertSame('pasha', $rank['next']['code']);
        $this->assertSame(30, $rank['remaining_trips']);

        $this->trips($rider, 230); // 250 in total
        $rank = app(RankService::class)->riderRank($rider->id);
        $this->assertSame('khedive', $rank['code']);
        $this->assertTrue($rank['next'] === null);
    }

    public function test_a_rank_never_drops_when_trips_stop(): void
    {
        $rider = $this->rider();
        $this->trips($rider, 50); // Pasha
        $this->assertSame('pasha', app(RankService::class)->riderRank($rider->id)['code']);

        Ride::query()->update(['completed_at' => now()->subYears(2)]);

        $this->assertSame('pasha', app(RankService::class)->riderRank($rider->id)['code']);
    }

    public function test_the_captain_rank_climbs_with_lifetime_trips(): void
    {
        // The captain's first rung asks for zero trips: it is reached from day one.
        $rank = app(RankService::class)->captainRank($this->driver->fresh());
        $this->assertSame('arabgy', $rank['code']);
        $this->assertTrue($rank['reached']);
        $this->assertSame('hantourgy', $rank['next']['code']);
        $this->assertSame(1000, $rank['remaining_trips']);

        for ($i = 0; $i < 1000; $i++) {
            Ride::factory()->create([
                'rider_id' => $this->riderUser->id, 'driver_id' => $this->driver->id,
                'vehicle_type_id' => $this->vehicleType->id, 'vehicle_id' => $this->vehicle->id,
                'status' => RideStatus::RideCompleted, 'payment_method' => 'cash',
                'agreed_fare' => 80, 'actual_distance' => 5.0, 'actual_duration' => 15,
                'completed_at' => now(), 'picked_up_at' => now()->subMinutes(15),
            ]);
        }

        $rank = app(RankService::class)->captainRank($this->driver->fresh());
        $this->assertSame('hantourgy', $rank['code']);
        $this->assertSame('moallem_tafa', $rank['next']['code']);
        // A rating no longer holds a captain back: trips are the only gate.
        $this->driver->update(['average_rating' => 3.1]);
        $this->assertSame('hantourgy', app(RankService::class)->captainRank($this->driver->fresh())['code']);
    }

    public function test_the_completion_hook_stores_the_rank(): void
    {
        $rider = $this->rider();
        $ride = Ride::factory()->create([
            'rider_id' => $rider->id, 'driver_id' => $this->driver->id,
            'vehicle_type_id' => $this->vehicleType->id, 'vehicle_id' => $this->vehicle->id,
            'status' => RideStatus::RideCompleted, 'payment_method' => 'cash',
            'agreed_fare' => 80, 'actual_distance' => 5.0, 'actual_duration' => 15,
            'completed_at' => now(), 'picked_up_at' => now()->subMinutes(15),
        ]);

        app(LoyaltyService::class)->onRideCompleted($ride);

        // One trip earns the rider the first rung; the captain's first rung asks
        // for zero trips, so the hook stores it too.
        $this->assertSame('mosafer', $rider->fresh()->rank_code);
        $this->assertSame('arabgy', $this->driver->fresh()->rank_code);
    }

    public function test_the_api_returns_the_rank_next_to_the_point_tier(): void
    {
        $rider = $this->rider();
        $this->trips($rider, 5);
        Sanctum::actingAs($rider);

        $res = $this->getJson('/api/v1/loyalty/me')->assertOk();
        $res->assertJsonPath('data.rank.code', 'andy');
        $res->assertJsonPath('data.rank.trips', 5);
        // The point tier is untouched: still there, still the discount owner.
        $this->assertNotNull($res->json('data.tier'));
        $this->assertCount(4, $res->json('data.tiers'));
    }

    public function test_a_missing_rank_column_never_costs_the_trip_its_points(): void
    {
        // The code can reach the server before the migration does. The rank write
        // then fails on an unknown column - and that must cost the rank only, never
        // the points, the discount or the bonus of the trip.
        Setting::updateOrCreate(['key' => 'loyalty_config'], ['value' => json_encode(['programs_enabled' => true]), 'group' => 'loyalty', 'type' => 'json']);
        $rider = $this->rider();
        $ride = Ride::factory()->create([
            'rider_id' => $rider->id, 'driver_id' => $this->driver->id,
            'vehicle_type_id' => $this->vehicleType->id, 'vehicle_id' => $this->vehicle->id,
            'status' => RideStatus::RideCompleted, 'payment_method' => 'cash',
            'agreed_fare' => 80, 'actual_distance' => 5.0, 'actual_duration' => 15,
            'completed_at' => now(), 'picked_up_at' => now()->subMinutes(15),
        ]);

        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['rank_code', 'rank_updated_at']));
        Schema::table('drivers', fn (Blueprint $t) => $t->dropColumn(['rank_code', 'rank_updated_at']));

        app(LoyaltyService::class)->onRideCompleted($ride);

        $this->assertDatabaseHas('loyalty_points', ['ride_id' => $ride->id, 'role' => 'rider']);
        $this->assertDatabaseHas('loyalty_points', ['ride_id' => $ride->id, 'role' => 'captain']);
    }
}
