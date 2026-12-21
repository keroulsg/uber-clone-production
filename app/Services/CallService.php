<?php

namespace App\Services;

use App\Enums\RideStatus;
use App\Models\CallSession;
use App\Models\Notification;
use App\Models\Ride;
use App\Models\Setting;
use App\Models\User;
use App\Services\Settings\PlatformSettings;

/**
 * In-app voice call between the rider and the captain. The audio goes straight between the two
 * phones (WebRTC); our server only passes the offer, the answer and the network candidates, so
 * no phone number is ever shown and no telephony company is paid.
 */
class CallService
{
    public function enabled(): bool
    {
        foreach (['in_app_calls_enabled', 'masked_calls_enabled'] as $key) {
            $setting = Setting::cached($key);
            if ($setting !== null && $setting !== '') {
                return in_array((string) $setting, ['1', 'true', 'on'], true);
            }
        }

        return (bool) config('calls.enabled', false);
    }

    /** What the app hands to RTCPeerConnection. STUN is free; TURN is only there when configured. */
    public function iceServers(): array
    {
        $servers = [];
        $stun = (array) config('calls.stun', []);
        if ($stun !== []) {
            $servers[] = ['urls' => array_values($stun)];
        }

        $turnUrl = (string) config('calls.turn.url');
        if ($turnUrl !== '') {
            $servers[] = [
                'urls' => [$turnUrl],
                'username' => (string) config('calls.turn.username'),
                'credential' => (string) config('calls.turn.credential'),
            ];
        }

        return $servers;
    }

    public function start(Ride $ride, User $caller): CallSession
    {
        if (! $this->enabled()) {
            throw new \RuntimeException('Calling from the app is not switched on yet', 503);
        }

        if (! in_array($ride->status, [RideStatus::DriverAssigned, RideStatus::DriverArrived, RideStatus::RideStarted], true)) {
            throw new \RuntimeException('You can only call while the ride is running', 422);
        }

        $driverUser = $ride->driver?->user;
        if (! $ride->driver_id || ! $driverUser) {
            throw new \RuntimeException('No captain is on this ride yet', 422);
        }

        $isRider = (int) $ride->rider_id === (int) $caller->id;
        $isDriver = (int) $driverUser->id === (int) $caller->id;
        if (! $isRider && ! $isDriver) {
            throw new \RuntimeException('Ride not found', 404);
        }

        $calleeId = $isRider ? (int) $driverUser->id : (int) $ride->rider_id;

        // One live call per ride: pressing call again returns the same session instead of ringing twice
        $live = CallSession::where('ride_id', $ride->id)->whereIn('status', ['ringing', 'active'])->where('expires_at', '>', now())->latest('id')->first();
        if ($live && $live->isLive()) {
            return $live;
        }

        $session = CallSession::create([
            'ride_id' => $ride->id,
            'caller_user_id' => $caller->id,
            'callee_user_id' => $calleeId,
            'caller_role' => $isRider ? 'rider' : 'driver',
            'kind' => 'webrtc_voice',
            'provider' => PlatformSettings::string('calls_provider') === 'phone' ? 'phone' : 'webrtc',
            'status' => 'ringing',
            'started_at' => now(),
            'expires_at' => now()->addMinutes(max(1, PlatformSettings::int('calls_ttl_minutes'))),
        ]);

        Notification::create([
            'type' => 'call_incoming',
            'notifiable_type' => User::class,
            'notifiable_id' => $calleeId,
            'data' => [
                'call_session_id' => $session->id,
                'ride_id' => $ride->id,
                'from' => $isRider ? 'rider' : 'driver',
                'message' => $isRider ? 'The rider is calling you in the app.' : 'The captain is calling you in the app.',
            ],
        ]);

        return $session;
    }

    public function offer(CallSession $session, User $user, array $sdp): CallSession
    {
        $this->assertParticipant($session, $user);
        $this->assertLive($session);

        if ((int) $session->caller_user_id !== (int) $user->id) {
            throw new \RuntimeException('Only the caller sends the offer', 403);
        }

        $session->update(['offer' => $sdp]);

        return $session->fresh();
    }

    public function answer(CallSession $session, User $user, array $sdp): CallSession
    {
        $this->assertParticipant($session, $user);
        $this->assertLive($session);

        if ((int) $session->callee_user_id !== (int) $user->id) {
            throw new \RuntimeException('Only the person being called sends the answer', 403);
        }

        $session->update(['answer' => $sdp, 'status' => 'active']);

        return $session->fresh();
    }

    public function candidate(CallSession $session, User $user, array $candidate): CallSession
    {
        $this->assertParticipant($session, $user);
        $this->assertLive($session);

        $mine = (int) $session->caller_user_id === (int) $user->id;
        $key = $mine ? 'ice_caller' : 'ice_callee';
        $list = $session->{$key} ?? [];
        $list[] = $candidate;

        $session->update([$key => $list]);

        return $session->fresh();
    }

    public function end(CallSession $session, User $user): CallSession
    {
        $this->assertParticipant($session, $user);

        if ($session->status !== 'ended') {
            $session->update(['status' => 'ended', 'ended_at' => now()]);
        }

        return $session->fresh();
    }

    /** Everything the app needs to run the call, from whichever side is asking. */
    public function state(CallSession $session, User $user): array
    {
        $this->assertParticipant($session, $user);

        $mine = (int) $session->caller_user_id === (int) $user->id;

        return [
            'id' => $session->id,
            'ride_id' => $session->ride_id,
            'role' => $mine ? 'caller' : 'callee',
            'status' => $session->status,
            'enabled' => $this->enabled(),
            'ice_servers' => $this->iceServers(),
            'offer' => $session->offer,
            'answer' => $session->answer,
            'ice_from_caller' => $session->ice_caller ?? [],
            'ice_from_callee' => $session->ice_callee ?? [],
            'expires_at' => $session->expires_at?->toIso8601String(),
        ];
    }

    private function assertParticipant(CallSession $session, User $user): void
    {
        if (! in_array((int) $user->id, [(int) $session->caller_user_id, (int) $session->callee_user_id], true)) {
            throw new \RuntimeException('Call not found', 404);
        }
    }

    private function assertLive(CallSession $session): void
    {
        if (! $session->isLive()) {
            throw new \RuntimeException('This call has ended', 422);
        }
    }
}
