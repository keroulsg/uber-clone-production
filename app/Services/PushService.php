<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Push notifications to a user's registered phones. Never throws: a push failure must not fail a ride action. */
class PushService
{
    /** From a web request: send after the response is out. From a worker or command: send now (terminate hooks do not run per job). */
    public function afterResponse(int $userId, string $title, string $body, array $data = [], bool $high = false): void
    {
        $send = fn () => $this->toUser($userId, $title, $body, $data, $high);
        app()->runningInConsole() ? $send() : app()->terminating($send);
    }

    /** @param array<string, scalar|null> $data */
    public function toUser(int $userId, string $title, string $body, array $data = [], bool $high = false): void
    {
        try {
            $tokens = DB::table('device_tokens')->where('user_id', $userId)->pluck('token')->all();
            if (! $tokens) {
                return;
            }
            if (config('push.driver') !== 'fcm') {
                Log::info('push (log driver)', ['user_id' => $userId, 'title' => $title, 'body' => $body, 'devices' => count($tokens)]);

                return;
            }
            $auth = $this->accessToken();
            foreach ($tokens as $token) {
                $this->sendOne($auth, $token, $title, $body, $data, $high);
            }
        } catch (Throwable $e) {
            Log::warning('push failed: '.$e->getMessage());
        }
    }

    private function sendOne(string $auth, string $token, string $title, string $body, array $data, bool $high): void
    {
        $project = config('push.fcm.project_id');
        $message = [
            'token' => $token,
            'notification' => ['title' => $title, 'body' => $body],
            'data' => array_map('strval', array_filter($data, fn ($v) => $v !== null)),
            'android' => ['priority' => $high ? 'HIGH' : 'NORMAL', 'notification' => ['channel_id' => config('push.fcm.android_channel')]],
            'apns' => ['headers' => ['apns-priority' => $high ? '10' : '5'], 'payload' => ['aps' => ['sound' => 'default']]],
        ];
        $res = Http::withToken($auth)->timeout(config('push.fcm.timeout'))->acceptJson()
            ->post("https://fcm.googleapis.com/v1/projects/{$project}/messages:send", ['message' => $message]);
        if ($res->failed()) {
            $status = $res->json('error.status');
            if (in_array($status, ['NOT_FOUND', 'UNREGISTERED'], true) || ($res->status() === 404)) {
                DB::table('device_tokens')->where('token', $token)->delete(); // the app was uninstalled
            } else {
                Log::warning('FCM rejected a push', ['status' => $res->status(), 'error' => $status]);
            }
        }
    }

    /** OAuth2 access token from the service account (JWT bearer grant), cached for 50 minutes. */
    private function accessToken(): string
    {
        return Cache::remember('push:fcm:token', 3000, function () {
            $path = config('push.fcm.credentials');
            $key = $path && is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
            if (! $key || empty($key['private_key']) || empty($key['client_email'])) {
                throw new \RuntimeException('FCM credentials file missing or invalid');
            }
            $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
            $now = time();
            $head = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
            $claims = $b64(json_encode(['iss' => $key['client_email'], 'scope' => 'https://www.googleapis.com/auth/firebase.messaging', 'aud' => $key['token_uri'] ?? 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600]));
            openssl_sign("$head.$claims", $sig, $key['private_key'], OPENSSL_ALGO_SHA256);
            $res = Http::asForm()->timeout(config('push.fcm.timeout'))->post($key['token_uri'] ?? 'https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => "$head.$claims.".$b64($sig),
            ]);
            if (! $res->ok() || ! $res->json('access_token')) {
                throw new \RuntimeException('FCM token exchange failed: '.$res->status());
            }

            return $res->json('access_token');
        });
    }
}
