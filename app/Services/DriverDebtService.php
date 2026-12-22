<?php

namespace App\Services;

use App\Models\Driver;
use App\Models\DriverDebt;
use App\Models\Notification;
use App\Models\Setting;
use App\Models\User;
use App\Services\Settings\PlatformSettings;
use Illuminate\Database\Eloquent\Collection;

class DriverDebtService
{
    public function getTotalOutstanding(int $driverId): float
    {
        return (float) DriverDebt::where('driver_id', $driverId)
            ->whereNull('paid_at')
            ->sum('amount');
    }

    public function getDebts(int $driverId): Collection
    {
        return DriverDebt::where('driver_id', $driverId)
            ->whereNull('paid_at')
            ->get();
    }

    public function markAsPaid(int $debtId): bool
    {
        return DriverDebt::where('id', $debtId)->update(['paid_at' => now()]);
    }

    /** Debt limit in EGP. Setting `driver_debt_limit` wins over config. */
    public function limit(): float
    {
        $setting = Setting::where('key', 'driver_debt_limit')->value('value');

        return $setting !== null && is_numeric($setting)
            ? (float) $setting
            : (float) config('driver.debt_limit', 500.00);
    }

    /** Warning threshold in EGP. The `driver_debt_warning` setting wins; otherwise 70% of the limit. */
    public function warningThreshold(): float
    {
        $setting = Setting::where('key', 'driver_debt_warning')->value('value');

        if ($setting !== null && is_numeric($setting)) {
            return (float) $setting;
        }

        return round($this->limit() * (float) config('driver.debt_warning_ratio', 0.7), 2);
    }

    /** Of the given drivers, the ids whose outstanding debt is at or over the limit. One query. */
    public function lockedAmong(array $driverIds): array
    {
        $limit = $this->limit();
        if ($limit <= 0 || ! $driverIds) {
            return [];
        }

        return DriverDebt::whereIn('driver_id', $driverIds)
            ->whereNull('paid_at')
            ->groupBy('driver_id')
            ->havingRaw('SUM(amount) >= '.number_format($limit, 2, '.', ''))
            ->pluck('driver_id')
            ->all();
    }

    public function isLocked(int $driverId): bool
    {
        $limit = $this->limit();

        return $limit > 0 && $this->getTotalOutstanding($driverId) >= $limit;
    }

    public function status(int $driverId): array
    {
        $outstanding = $this->getTotalOutstanding($driverId);
        $limit = $this->limit();

        return [
            'outstanding' => round($outstanding, 2),
            'limit' => $limit,
            'warning_threshold' => $this->warningThreshold(),
            'percent_used' => $limit > 0 ? round($outstanding / $limit * 100, 1) : 0,
            'locked' => $limit > 0 && $outstanding >= $limit,
            'warning' => $limit > 0 && $outstanding >= $this->warningThreshold() && $outstanding < $limit,
            'remaining_before_lock' => round(max(0, $limit - $outstanding), 2),
            'platform_instapay_address' => PlatformSettings::string('platform_instapay_address') ?: null,
        ];
    }

    /**
     * Call after debt is added or paid. Locks the driver offline at the limit,
     * warns once when the warning threshold is crossed, and clears the flags
     * after payment brings the debt back down.
     */
    public function refreshDriverState(Driver $driver): array
    {
        $status = $this->status($driver->id);

        if ($status['locked']) {
            $updates = [];
            if ($driver->is_online) {
                $updates['is_online'] = false;
            }
            if (! $driver->debt_locked_at) {
                $updates['debt_locked_at'] = now();
                $this->notify($driver, 'debt_locked',
                    "Your account is locked from going online. Unpaid commission {$status['outstanding']} EGP reached the limit of {$status['limit']} EGP. Pay it by InstaPay and upload the receipt.");
            }
            if ($updates) {
                $driver->forceFill($updates)->save();
            }
        } else {
            $updates = [];
            if ($driver->debt_locked_at) {
                $updates['debt_locked_at'] = null;
                $this->notify($driver, 'debt_unlocked', 'Your commission was settled. You can go online again.');
            }
            if ($status['warning']) {
                if (! $driver->debt_warning_sent_at) {
                    $updates['debt_warning_sent_at'] = now();
                    $this->notify($driver, 'debt_warning',
                        "You have used {$status['percent_used']}% of your commission limit ({$status['outstanding']} of {$status['limit']} EGP). Pay by InstaPay before you are locked.");
                }
            } elseif ($driver->debt_warning_sent_at) {
                $updates['debt_warning_sent_at'] = null;
            }
            if ($updates) {
                $driver->forceFill($updates)->save();
            }
        }

        return $status;
    }

    private function notify(Driver $driver, string $type, string $message): void
    {
        if (! $driver->user_id) {
            return;
        }

        Notification::create([
            'type' => $type,
            'notifiable_type' => User::class,
            'notifiable_id' => $driver->user_id,
            'data' => ['message' => $message],
        ]);
    }
}
