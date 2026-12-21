<?php

namespace App\Services;

use App\Models\Notification;
use App\Models\Referral;
use App\Models\Ride;
use App\Models\User;
use App\Services\Settings\PlatformSettings;

class ReferralService
{
    public function codeFor(User $user): string
    {
        if ($user->referral_code) {
            return $user->referral_code;
        }
        // No 0/O/1/I so a code read aloud or typed from a screenshot survives
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        do {
            $code = collect(range(1, 8))->map(fn () => $alphabet[random_int(0, strlen($alphabet) - 1)])->implode('');
        } while (User::where('referral_code', $code)->exists());
        $user->forceFill(['referral_code' => $code])->save();

        return $code;
    }

    /** Called at registration. The request validator already checked the code exists. */
    public function attach(User $newUser, ?string $code): ?Referral
    {
        if (! $code) {
            return null;
        }
        $referrer = User::where('referral_code', strtoupper(trim($code)))->first();
        if (! $referrer || $referrer->id === $newUser->id) {
            return null;
        }

        return Referral::firstOrCreate(['referred_id' => $newUser->id], ['referrer_id' => $referrer->id, 'status' => 'pending']);
    }

    /** Called when a ride completes, for each person on it. Only the first qualifying ride counts. */
    public function qualify(int $userId, Ride $ride): void
    {
        $fare = (float) ($ride->actual_fare ?? $ride->agreed_fare ?? 0);
        if ($fare < PlatformSettings::float('referral_min_fare')) {
            return;
        }
        $ref = Referral::where('referred_id', $userId)->where('status', 'pending')->first();
        if (! $ref) {
            return;
        }
        $ref->update(['status' => 'qualified', 'qualified_ride_id' => $ride->id, 'qualified_at' => now()]);

        Notification::create([
            'type' => 'referral_qualified',
            'notifiable_type' => User::class,
            'notifiable_id' => $ref->referrer_id,
            'data' => ['referral_id' => $ref->id, 'message' => 'A friend you invited completed their first ride.'],
        ]);
    }

    public function stats(User $user): array
    {
        $q = Referral::where('referrer_id', $user->id);

        return [
            'code' => $this->codeFor($user),
            'invited' => (clone $q)->count(),
            'qualified' => (clone $q)->whereIn('status', ['qualified', 'rewarded'])->count(),
            'rewarded' => (clone $q)->where('status', 'rewarded')->count(),
            'reward_amount' => PlatformSettings::float('referral_reward'),
            'qualify_min_fare' => PlatformSettings::float('referral_min_fare'),
        ];
    }
}
