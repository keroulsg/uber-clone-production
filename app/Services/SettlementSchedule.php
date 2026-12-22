<?php

namespace App\Services;

use App\Models\Driver;
use App\Services\Settings\PlatformSettings;
use Illuminate\Support\Carbon;

/**
 * When a captain's weekly settlement is due, and whether he is late.
 *
 * Read only. This class answers questions: it never deducts, transfers, or opens and closes a
 * captain's account. The owner's rule is that the captain transfers what he owes to the platform;
 * everything here is a date and a label on top of the debt that DriverDebtService already tracks.
 */
class SettlementSchedule
{
    public const TIMEZONE = 'Africa/Cairo';

    /** weekly | biweekly | monthly, from the settlement_period setting. */
    public function period(): string
    {
        $period = PlatformSettings::string('settlement_period');

        return in_array($period, ['weekly', 'biweekly', 'monthly'], true) ? $period : 'weekly';
    }

    /** The first moment of the settlement period that contains $now. */
    public function periodStart(?Carbon $now = null): Carbon
    {
        $now = ($now ?? now())->copy()->timezone(self::TIMEZONE)->startOfDay();

        return match ($this->period()) {
            'monthly' => $now->copy()->startOfMonth(),
            'biweekly' => $this->biweeklyStart($now),
            default => $now->copy()->startOfWeek(Carbon::MONDAY),
        };
    }

    /** Two-week blocks counted from a fixed Monday, so the answer never drifts. */
    private function biweeklyStart(Carbon $now): Carbon
    {
        $anchor = Carbon::parse('2026-01-05', self::TIMEZONE)->startOfWeek(Carbon::MONDAY);
        $weeks = (int) floor($anchor->diffInWeeks($now->copy()->startOfWeek(Carbon::MONDAY)));

        return $anchor->copy()->addWeeks(intdiv($weeks, 2) * 2);
    }

    /** The last moment of that period, one second before the next one starts. */
    public function periodEnd(?Carbon $now = null): Carbon
    {
        $start = $this->periodStart($now);

        return match ($this->period()) {
            'monthly' => $start->copy()->endOfMonth()->startOfSecond(),
            'biweekly' => $start->copy()->addWeeks(2)->subSecond(),
            default => $start->copy()->addWeek()->subSecond(),
        };
    }

    /**
     * The moment the settlement for the period that just closed is due: settlement_due_day at
     * settlement_due_time in Cairo, on or after the day the period ends.
     */
    public function dueAt(?Carbon $now = null): Carbon
    {
        $now = ($now ?? now())->copy()->timezone(self::TIMEZONE);
        $day = max(0, min(6, PlatformSettings::int('settlement_due_day')));
        [$hour, $minute] = $this->dueTime();

        // The period that has already closed: what the captain owes now is the period before this one.
        $closedAt = $this->periodStart($now)->copy()->subSecond();

        $due = $closedAt->copy()->startOfDay()->setTime($hour, $minute);
        $due->addDays(($day - $due->dayOfWeek + 7) % 7);
        if ($due->lt($closedAt)) {
            $due->addDays(7);
        }

        return $due;
    }

    /** The grace the owner allows after the due time, in days. */
    public function graceDays(): int
    {
        return max(0, PlatformSettings::int('settlement_grace_days'));
    }

    /**
     * due     - the period closed and nothing has been paid yet, still inside the due time and grace
     * overdue - the due time plus grace has passed and money is still owed
     * paid    - nothing outstanding for this captain
     * none    - settlement is switched off for him (no period configured)
     */
    public function status(int $driverId, ?Carbon $now = null): array
    {
        return $this->statusFromAmount(
            app(DriverDebtService::class)->getTotalOutstanding($driverId),
            $now
        );
    }

    /** The same answer when the caller already holds the outstanding amount (a list, for example). */
    public function statusFromAmount(float $outstanding, ?Carbon $now = null): array
    {
        $now = ($now ?? now())->copy()->timezone(self::TIMEZONE);
        $dueAt = $this->dueAt($now);
        $lateAfter = $dueAt->copy()->addDays($this->graceDays());

        $status = match (true) {
            $outstanding <= 0.0 => 'paid',
            $now->gt($lateAfter) => 'overdue',
            default => 'due',
        };

        return [
            'status' => $status,
            'overdue' => $status === 'overdue',
            'outstanding' => round($outstanding, 2),
            'period' => $this->period(),
            'period_start' => $this->periodStart($now)->toIso8601String(),
            'period_end' => $this->periodEnd($now)->toIso8601String(),
            'due_at' => $dueAt->toIso8601String(),
            'late_after' => $lateAfter->toIso8601String(),
            'grace_days' => $this->graceDays(),
            'direction' => 'captain_to_platform',
        ];
    }

    /** The same answer for one driver, ready to hang on a resource. */
    public function forDriver(Driver $driver, ?Carbon $now = null): array
    {
        return $this->status((int) $driver->id, $now);
    }

    /** @return array{0:int,1:int} hour and minute from settlement_due_time, falling back to noon. */
    private function dueTime(): array
    {
        $raw = PlatformSettings::string('settlement_due_time');

        if (preg_match('/^(\d{1,2}):(\d{2})$/', $raw, $m) === 1) {
            return [min(23, (int) $m[1]), min(59, (int) $m[2])];
        }

        return [12, 0];
    }
}
