<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Wallet;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Backend audit fixes: intercity address search scope, super-admin parity, one wallet per user. */
class BackendAuditFixesTest extends TestCase
{
    use RefreshDatabase;

    private function photon(): array
    {
        return ['features' => [
            ['properties' => ['osm_type' => 'R', 'osm_id' => 9, 'name' => 'الغردقة', 'city' => 'الغردقة', 'state' => 'البحر الأحمر'], 'geometry' => ['coordinates' => [33.8116, 27.2579]]],
        ]];
    }

    public function test_city_search_keeps_the_cairo_giza_box(): void
    {
        Http::fake(['*/api/*' => Http::response($this->photon())]);
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/places/search?q=الغردقة')->assertOk();

        Http::assertSent(fn ($request) => str_contains(urldecode($request->url()), 'bbox='.config('places.bbox')));
    }

    public function test_egypt_scope_searches_the_whole_country_for_intercity_destinations(): void
    {
        Http::fake(['*/api/*' => Http::response($this->photon())]);
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/places/search?q=الغردقة&scope=egypt')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'الغردقة');

        [$minLat, $maxLat, $minLng, $maxLng] = config('intercity.bbox');
        $expected = implode(',', [$minLng, $minLat, $maxLng, $maxLat]);
        Http::assertSent(fn ($request) => str_contains(urldecode($request->url()), 'bbox='.$expected));
    }

    public function test_unknown_scope_is_rejected(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/places/search?q=test&scope=world')->assertStatus(422);
    }

    public function test_super_admin_reaches_admin_routes_like_an_admin(): void
    {
        $super = User::factory()->create(['is_active' => true]);
        $super->roles()->attach(Role::findOrCreate('super-admin')->id);
        Sanctum::actingAs($super);

        $this->getJson('/api/v1/admin/dashboard')->assertOk();

        $plain = User::factory()->create(['is_active' => true]);
        $plain->roles()->attach(Role::findOrCreate('rider')->id);
        Sanctum::actingAs($plain);

        $this->getJson('/api/v1/admin/dashboard')->assertStatus(403);
    }

    public function test_a_user_cannot_have_two_wallets(): void
    {
        $user = User::factory()->create();
        Wallet::create(['user_id' => $user->id, 'balance' => 0, 'currency' => 'EGP']);

        $this->expectException(QueryException::class);
        Wallet::create(['user_id' => $user->id, 'balance' => 0, 'currency' => 'EGP']);
    }
}
