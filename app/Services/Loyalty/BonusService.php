<?php

namespace App\Services\Loyalty;

use App\Enums\RideStatus;
use App\Models\BonusRule;
use App\Models\Driver;
use App\Models\DriverBonusAward;
use App\Models\DriverDebt;
use App\Models\Notification;
use App\Models\Ride;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\DriverDebtService;
use App\Services\LedgerPostingService;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Trip-count bonuses. A reward is a credit against the captain's commission debt plus a journal entry. */
class BonusService
{
    private function tz(): string
    {
        return config('loyalty.timezone', 'Africa/Cairo');
    }

    /** Egyptian week: Saturday to Friday. */
    private function window(BonusRule $rule, Carbon $now): array
    {
        $local = $now->copy()->timezone($this->tz());
        if ($rule->period === 'weekly') {
            $start = $local->copy()->startOfWeek(Carbon::SATURDAY);

            return [$start->utc(), $start->copy()->addDays(7)->utc(), $start->format('o-\WW-sat')];
        }
        $start = $local->copy()->startOfDay();

        return [$start->utc(), $start->copy()->addDay()->utc(), $start->format('Y-m-d')];
    }

    private function qualifyingTrips(Driver $driver, Carbon $from, Carbon $to, ?BonusRule $rule = null)
    {
        $rides = Ride::where('driver_id', $driver->id)->whereIn('status', [RideStatus::RideCompleted, RideStatus::Completed])
            ->whereBetween('completed_at', [$from, $to])->orderBy('id')->get();
        $rides = $rides->filter(fn (Ride $r) => TripQualifier::qualifies($r));

        if ($rule && $rule->peak_start && $rule->peak_end) {
            $rides = $rides->filter(function (Ride $r) use ($rule) {
                $t = ($r->picked_up_at ?? $r->created_at)->copy()->timezone($this->tz())->format('H:i');

                return $t >= $rule->peak_start && $t < $rule->peak_end;
            });
        }

        return $rides;
    }

    /** @return array<int, array> one entry per active rule */
    public function progress(Driver $driver, ?Carbon $now = null): array
    {
        $now ??= now();
        $out = [];
        foreach (BonusRule::where('is_active', true)->orderBy('period')->orderBy('target_trips')->get() as $rule) {
            if (($rule->starts_at && $now->lt($rule->starts_at)) || ($rule->ends_at && $now->gt($rule->ends_at))) {
                continue;
            }
            [$from, $to, $key] = $this->window($rule, $now);

            if ($rule->streak_days) {
                [$count, $key] = $this->streak($driver, $rule, $now);
                $target = (int) $rule->streak_days;
            } else {
                $count = $this->qualifyingTrips($driver, $from, $to, $rule)->count();
                $target = (int) $rule->target_trips;
            }

            $reasons = [];
            if ($rule->min_rating !== null && (float) $driver->average_rating < (float) $rule->min_rating) {
                $reasons[] = 'rating_too_low';
            }
            if ($rule->min_acceptance_rate !== null && (float) $driver->acceptance_rate < (float) $rule->min_acceptance_rate) {
                $reasons[] = 'acceptance_too_low';
            }

            $out[] = [
                'rule_id' => $rule->id, 'name' => $rule->name, 'name_ar' => $rule->name_ar, 'period' => $rule->period,
                'type' => $rule->streak_days ? 'streak' : ($rule->peak_start ? 'peak' : 'trips'),
                'peak_window' => $rule->peak_start ? [$rule->peak_start, $rule->peak_end] : null,
                'reward' => (float) $rule->reward_amount, 'current' => min($count, $target), 'target' => $target,
                'percent' => round(min(1, $count / max(1, $target)) * 100), 'reached' => $count >= $target,
                'eligible' => ! $reasons, 'blocked_by' => $reasons, 'period_key' => $key,
                'awarded' => DriverBonusAward::where('bonus_rule_id', $rule->id)->where('driver_id', $driver->id)->where('period_key', $key)->exists(),
                'ends_at' => $rule->period === 'weekly' ? $to->toIso8601String() : $to->toIso8601String(),
            ];
        }

        return $out;
    }

    /** Consecutive local days ending today with at least one qualifying trip. */
    private function streak(Driver $driver, BonusRule $rule, Carbon $now): array
    {
        $local = $now->copy()->timezone($this->tz())->startOfDay();
        $days = $this->qualifyingTrips($driver, $local->copy()->subDays(60)->utc(), $now->copy()->addMinute())
            ->map(fn (Ride $r) => $r->completed_at->copy()->timezone($this->tz())->format('Y-m-d'))->unique()->flip();
        $len = 0;
        $cursor = $local->copy();
        while ($days->has($cursor->format('Y-m-d'))) {
            $len++;
            $cursor->subDay();
        }
        $start = $cursor->copy()->addDay()->format('Y-m-d');
        $n = (int) $rule->streak_days;

        return [$len, "streak:{$start}:".intdiv($len, max(1, $n))];
    }

    /** Pays every reached, eligible, not yet awarded rule. Safe to call as often as you like. */
    public function evaluate(Driver $driver, ?Carbon $now = null): int
    {
        // Trip bonuses are an admin-managed program of their own: they do not need the
        // points and tiers switch. A rule that exists is a rule the owner wants paid.
        $paid = 0;
        foreach ($this->progress($driver, $now) as $p) {
            if ($p['reached'] && $p['eligible'] && ! $p['awarded']) {
                $paid += $this->award($driver, BonusRule::find($p['rule_id']), $p['period_key'], $p['target']) ? 1 : 0;
            }
        }

        return $paid;
    }

    private function award(Driver $driver, BonusRule $rule, string $periodKey, int $trips): bool
    {
        try {
            DB::transaction(function () use ($driver, $rule, $periodKey, $trips) {
                $award = DriverBonusAward::create(['bonus_rule_id' => $rule->id, 'driver_id' => $driver->id, 'period_key' => $periodKey, 'amount' => $rule->reward_amount, 'trips_counted' => $trips]);
                DriverDebt::create(['driver_id' => $driver->id, 'ride_id' => null, 'type' => 'bonus_credit', 'amount' => -(float) $rule->reward_amount]);
                $f = number_format((float) $rule->reward_amount, 2, '.', '');
                app(LedgerPostingService::class)->post("bonus-award-{$award->id}", "Trip bonus: {$rule->name}", [
                    ['account' => 'bonus_expense', 'type' => 'expense', 'debit' => $f],
                    ['account' => "cash_held_by_driver:{$driver->user_id}", 'type' => 'asset', 'credit' => $f, 'user_id' => $driver->user_id],
                ], 'bonus_award', $award->id);
                AuditLogService::log('bonus_awarded', null, 'system', DriverBonusAward::class, $award->id, (float) $rule->reward_amount, ['driver_id' => $driver->id, 'rule_id' => $rule->id, 'period' => $periodKey]);
                Notification::create(['type' => 'bonus_earned', 'notifiable_type' => User::class, 'notifiable_id' => $driver->user_id, 'data' => ['message' => "You earned a {$rule->reward_amount} EGP bonus: {$rule->name}", 'amount' => (float) $rule->reward_amount, 'rule' => $rule->name]]);
            });
        } catch (UniqueConstraintViolationException) {
            return false; // someone else already awarded this period
        }
        app(DriverDebtService::class)->refreshDriverState($driver);

        return true;
    }
}
