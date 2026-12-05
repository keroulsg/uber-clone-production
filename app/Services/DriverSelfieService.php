<?php

namespace App\Services;

use App\Models\Driver;
use App\Models\Setting;

/**
 * The captain sends a selfie and an admin looks at it: proof the account holder is the one
 * driving. When the check is switched on, a captain with no fresh approved selfie cannot go online.
 */
class DriverSelfieService
{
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
        $days = (int) config('selfie.valid_days', 30);

        $driver->update([
            'selfie_status' => $approved ? 'approved' : 'rejected',
            'selfie_reviewed_at' => now(),
            'selfie_reviewed_by' => $adminId,
            'selfie_rejection_reason' => $approved ? null : $reason,
            'selfie_expires_at' => $approved ? now()->addDays($days) : null,
        ]);

        return $driver->fresh();
    }

    public function blocksGoingOnline(Driver $driver): bool
    {
        if (! $this->required()) {
            return false;
        }

        if ($driver->selfie_status !== 'approved') {
            return true;
        }

        return $driver->selfie_expires_at !== null && $driver->selfie_expires_at->isPast();
    }
}
