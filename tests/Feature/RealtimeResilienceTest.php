<?php

namespace Tests\Feature;

use App\Events\DriverArrived;
use App\Models\Ride;
use App\Support\Realtime;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RealtimeResilienceTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_dead_websocket_server_does_not_break_the_request(): void
    {
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'k', 'broadcasting.connections.reverb.secret' => 's', 'broadcasting.connections.reverb.app_id' => 'a',
            'broadcasting.connections.reverb.options' => ['host' => '127.0.0.1', 'port' => 59999, 'scheme' => 'http', 'useTLS' => false],
        ]);
        app(BroadcastManager::class)->purge('reverb');

        $ride = Ride::factory()->create();
        Realtime::emit(new DriverArrived($ride));

        $this->assertTrue(true); // reaching this line is the assertion: no exception escaped
    }
}
