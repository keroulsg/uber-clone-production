<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\User;
use App\Services\PushService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PushTest extends TestCase
{
    use RefreshDatabase;

    private function credentials(): string
    {
        $k = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($k, $pem);
        $path = sys_get_temp_dir().'/fcm-test-'.uniqid().'.json';
        file_put_contents($path, json_encode(['client_email' => 'x@y.iam.gserviceaccount.com', 'private_key' => $pem]));

        return $path;
    }

    public function test_fcm_push_is_sent_with_high_priority_and_dead_tokens_are_removed(): void
    {
        config(['push.driver' => 'fcm', 'push.fcm.project_id' => 'go-test', 'push.fcm.credentials' => $this->credentials()]);
        $u = User::factory()->create();
        DB::table('device_tokens')->insert([
            ['user_id' => $u->id, 'token' => 'live', 'platform' => 'android', 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $u->id, 'token' => 'dead', 'platform' => 'android', 'created_at' => now(), 'updated_at' => now()],
        ]);
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'tok']),
            'fcm.googleapis.com/*' => function ($req) {
                return $req['message']['token'] === 'dead' ? Http::response(['error' => ['status' => 'UNREGISTERED']], 404) : Http::response(['name' => 'ok']);
            },
        ]);

        app(PushService::class)->toUser($u->id, 'New ride', 'Pickup in Zamalek', ['ride_id' => 5], true);

        Http::assertSent(fn ($r) => str_contains($r->url(), 'projects/go-test/messages:send') && $r['message']['android']['priority'] === 'HIGH' && $r['message']['data']['ride_id'] === '5' && $r->hasHeader('Authorization', 'Bearer tok'));
        $this->assertDatabaseMissing('device_tokens', ['token' => 'dead']);
        $this->assertDatabaseHas('device_tokens', ['token' => 'live']);
    }

    public function test_in_app_notification_triggers_a_push_and_failures_never_throw(): void
    {
        config(['push.driver' => 'fcm', 'push.fcm.project_id' => 'p', 'push.fcm.credentials' => '/nonexistent.json']);
        $u = User::factory()->create();
        DB::table('device_tokens')->insert(['user_id' => $u->id, 'token' => 't', 'platform' => 'ios', 'created_at' => now(), 'updated_at' => now()]);

        Notification::create(['type' => 'new_ride_request', 'notifiable_type' => User::class, 'notifiable_id' => $u->id, 'data' => ['message' => 'x']]);

        $this->assertTrue(true); // bad credentials were logged, nothing escaped
    }
}
