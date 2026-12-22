<?php

namespace App\Services;

use App\Models\Driver;
use App\Models\Setting;
use App\Services\Settings\PlatformSettings;

/**
 * The captain sends a selfie and an admin looks at it: proof the account holder is the one
 * driving. The owner's rule: the selfie is asked when the app opens, once per validity period,
 * not once per ride. Whether a missing selfie also blocks going online is its own switch
 * (selfie_blocks_online), off by default so no captain is locked out on the first day.
 */
class DriverSelfieService
{
    public const TIMEZONE = 'Africa/Cairo';

    public function required(): bool
    {
        $setting = Setting::cached('selfie_check_required');

        if ($setting !== null && $setting !== '') {
            return in_array((string) $setting, ['1', 'true', 'on'], true);
        }

        return (bool) config('selfie.required', false);
    }

    public function submit(Driver $driver, $file): Driver
    {
        $filename = $driver->id.'_selfie_'.time().'.'.$file->extension();
        $path = $file->storeAs('driver-selfies', $filename, 'local');
        if (! $path) {
            throw new \RuntimeException('Failed to store the selfie', 500);
        }

        $driver->update([
            'selfie_path' => $path,
            'selfie_status' => 'pending',
            'selfie_submitted_at' => now(),
            'selfie_reviewed_at' => null,
            'selfie_reviewed_by' => null,
            'selfie_rejection_reason' => null,
        ]);

        return $driver->fresh();
    }

    public function review(Driver $driver, bool $approved, ?string $reason, int $adminId): Driver
    {
        $driver->update([
            'selfie_status' => $approved ? 'approved' : 'rejected',
            'selfie_reviewed_at' => now(),
            'selfie_reviewed_by' => $adminId,
            'selfie_rejection_reason' => $approved ? null : $reason,
            'selfie_expires_at' => $approved ? $this->expiryFromNow() : null,
        ]);

        return $driver->fresh();
    }

    /**
     * When an approved selfie stops counting.
     *
     * Daily (the default): it is good for the rest of the calendar day in Cairo, so a captain who
     * sent one at 23:00 is asked again after midnight, not 24 hours later. Otherwise the old
     * rolling window of selfie_valid_days applies.
     */
    public function expiryFromNow(): \Illuminate\Support\Carbon
    {
        if (PlatformSettings::string('selfie_validity') !== 'days') {
            return now(self::TIMEZONE)->endOfDay();
        }

        return now()->addDays(max(1, PlatformSettings::int('selfie_valid_days')));
    }

    public function blocksGoingOnline(Driver $driver): bool
    {
        if (! $this->required()) {
            return false;
        }

        // Asked at app open, not enforced as a lockout unless the owner turns that on.
        if (! PlatformSettings::bool('selfie_blocks_online')) {
            return false;
        }

        if ($driver->selfie_status !== 'approved') {
            return true;
        }

        // The owner's rule is a calendar day in Cairo, not a rolling 24 hours: a selfie sent at
        // 23:00 is good until midnight, and the next day the captain sends a new one.
        if (PlatformSettings::string('selfie_validity') !== 'days') {
            $sentOn = $driver->selfie_reviewed_at ?? $driver->selfie_submitted_at;

            return $sentOn === null
                || $sentOn->timezone(self::TIMEZONE)->toDateString() !== now(self::TIMEZONE)->toDateString();
        }

        return $driver->selfie_expires_at !== null && $driver->selfie_expires_at->isPast();
    }
}
