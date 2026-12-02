<?php

namespace Tests\Feature;

use App\Models\Ride;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesRideActors;
use Tests\TestCase;

class IdempotencyTest extends TestCase
{
    use MakesRideActors, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeActors();
    }

    private function body(): array
    {
        return [
            'pickup_latitude' => 30.06, 'pickup_longitude' => 31.24, 'pickup_address' => 'A',
            'destination_latitude' => 30.04, 'destination_longitude' => 31.22, 'destination_address' => 'B',
            'vehicle_type_id' => $this->vehicleType->id, 'payment_method' => 'cash',
        ];
    }

    public function test_retry_with_same_key_returns_same_ride_without_duplicating(): void
    {
        $h = ['Idempotency-Key' => 'ride-key-0001'];

        $first = $this->actAsRider()->postJson('/api/v1/rides', $this->body(), $h)->assertStatus(201);
        $second = $this->actAsRider()->postJson('/api/v1/rides', $this->body(), $h)->assertStatus(201)
            ->assertHeader('Idempotent-Replay', 'true');

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertEquals(1, Ride::count());
    }

    public function test_same_key_different_body_is_rejected(): void
    {
        $h = ['Idempotency-Key' => 'ride-key-0002'];
        $this->actAsRider()->postJson('/api/v1/rides', $this->body(), $h)->assertStatus(201);

        $other = $this->body();
        $other['destination_address'] = 'Somewhere else';
        $this->actAsRider()->postJson('/api/v1/rides', $other, $h)->assertStatus(422);
        $this->assertEquals(1, Ride::count());
    }

    public function test_no_key_keeps_working(): void
    {
        $this->actAsRider()->postJson('/api/v1/rides', $this->body())->assertStatus(201);
    }

    public function test_bad_key_format_is_rejected(): void
    {
        $this->actAsRider()->postJson('/api/v1/rides', $this->body(), ['Idempotency-Key' => 'x'])->assertStatus(400);
    }
}
