<?php

namespace Tests\Feature;

use App\Models\SavedPlace;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlacesTest extends TestCase
{
    use RefreshDatabase;

    private function photon(): array
    {
        return ['features' => [
            ['properties' => ['osm_type' => 'W', 'osm_id' => 1, 'name' => 'ميدان التحرير', 'district' => 'وسط البلد', 'city' => 'القاهرة', 'osm_value' => 'square'], 'geometry' => ['coordinates' => [31.2357, 30.0444]]],
            ['properties' => ['osm_type' => 'N', 'osm_id' => 2, 'street' => 'شارع التحرير', 'city' => 'الجيزة'], 'geometry' => ['coordinates' => [31.2000, 30.0500]]],
        ]];
    }

    public function test_search_returns_saved_places_first_then_provider_results(): void
    {
        Http::fake(['*/api/*' => Http::response($this->photon())]);
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        SavedPlace::create(['user_id' => $user->id, 'label' => 'work', 'name' => 'مكتب التحرير', 'address' => 'x', 'latitude' => 30.01, 'longitude' => 31.2]);

        $r = $this->getJson('/api/v1/places/search?q=التحرير&lat=30.05&lng=31.23')->assertOk();
        $rows = $r->json('data');
        $this->assertSame('saved', $rows[0]['source']);
        $this->assertSame('search', $rows[1]['source']);
        $this->assertSame('ميدان التحرير', $rows[1]['name']);
        $this->assertFalse($r->json('meta.provider_error'));
    }

    public function test_provider_outage_still_answers(): void
    {
        Http::fake(['*' => Http::response('', 500)]);
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/places/search?q=التحرير')->assertOk()->assertJsonPath('meta.provider_error', true)->assertJsonPath('data', []);
    }

    public function test_short_query_makes_no_provider_call_and_needs_login(): void
    {
        Http::fake();
        $this->getJson('/api/v1/places/search?q=ab')->assertUnauthorized();
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/places/search?q=a')->assertOk()->assertJsonPath('data', []);
        Http::assertNothingSent();
    }

    public function test_reverse_geocoding(): void
    {
        Http::fake(['*/reverse*' => Http::response(['features' => [$this->photon()['features'][0]]])]);
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/places/reverse?lat=30.0444&lng=31.2357')->assertOk()->assertJsonPath('data.name', 'ميدان التحرير');
    }
}
