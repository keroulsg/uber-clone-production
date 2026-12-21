<?php

namespace App\Services;

use App\Enums\RideStatus;
use App\Models\Notification;
use App\Models\Ride;
use App\Models\RiderPenalty;
use App\Models\User;
use App\Services\Settings\PlatformSettings;
use Carbon\Carbon;

/**
 * The cancellation fee the owner asked for.
 *
 * When the rider cancels after the captain reached the pickup and waited long enough, the rider
 * owes a percent of the ORIGINAL fare (not of what is left). The fee is split: half to the captain,
 * half comes back to the rider as credit for a later ride.
 *
 * Every amount is computed in piastres (1 EGP = 100 piastres) and rounded there, so nothing is
 * lost to fractions: the captain's half is floored and the platform's half takes the odd piastre,
 * which stays on the platform's cancellation-fee balance (PlatformCreditService::POOL).
 */
class CancellationFeeService
{
    /** Why the fee does not apply, for the API answer and the log. */
    public function reason(Ride $ride, ?Carbon $now = null): string
    {
        $now ??= now();

        if (! $ride->driver_id) {
            return 'no_captain';
        }
        if (in_array($ride->status, [RideStatus::RideStarted, RideStatus::RideCompleted, RideStatus::Completed], true)) {
            return 'trip_started';
        }
        if (! $ride->waiting_started_at) {
            return 'captain_not_arrived';
        }

        $waited = Carbon::parse($ride->waiting_started_at)->diffInSeconds($now, false);
        $required = max(0, PlatformSettings::int('cancellation_wait_minutes')) * 60;
        if ($waited < $required) {
            return 'still_in_grace';
        }

        if ($this->originalFarePiastres($ride) <= 0) {
            return 'no_fare';
        }

        return 'applies';
    }

    public function applies(Ride $ride, ?Carbon $now = null): bool
    {
        return $this->reason($ride, $now) === 'applies';
    }

    /**
     * The fee, in money and in piastres.
     *
     * @return array{applies: bool, reason: string, fee: float, driver_share: float, platform_share: float, piastres: array<string, int>, rate: float, wait_minutes: int}
     */
    public function quote(Ride $ride, ?Carbon $now = null): array
    {
        $reason = $this->reason($ride, $now);
        $rate = max(0.0, min(50.0, PlatformSettings::float('cancellation_fee_rate')));
        $wait = max(0, PlatformSettings::int('cancellation_wait_minutes'));
        $original = $this->originalFarePiastres($ride);

        $fee = $reason === 'applies' ? (int) round($original * $rate / 100) : 0;
        $driver = intdiv($fee, 2);
        $credit = $fee - $driver; // the platform's half, including the odd piastre, goes back to the rider

        return [
            'applies' => $reason === 'applies',
            'reason' => $reason,
            'fee' => round($fee / 100, 2),
            'driver_share' => round($driver / 100, 2),
            'platform_share' => round($credit / 100, 2),
            'piastres' => ['fee' => $fee, 'driver_share' => $driver, 'platform_share' => $credit, 'original_fare' => $original],
            'rate' => $rate,
            'wait_minutes' => $wait,
        ];
    }

    /**
     * Record the fee: the rider owes it, the captain is owed his half, the rest becomes rider credit.
     * Idempotent per ride: a second call for the same ride changes nothing.
     *
     * @return array<string, mixed>|null the quote that was applied, or null when the fee does not apply
     */
    public function apply(Ride $ride, int $riderUserId): ?array
    {
        $quote = $this->quote($ride);
        if (! $quote['applies']) {
            return null;
        }

        if (RiderPenalty::where('ride_id', $ride->id)->where('rider_id', $riderUserId)->exists()) {
            return $quote;
        }

        $fee = number_format($quote['piastres']['fee'] / 100, 2, '.', '');
        $driverShare = number_format($quote['piastres']['driver_share'] / 100, 2, '.', '');
        $credit = number_format($quote['piastres']['platform_share'] / 100, 2, '.', '');

        RiderPenalty::create([
            'rider_id' => $riderUserId,
            'ride_id' => $ride->id,
            'amount' => $fee,
            'reason' => 'Late cancellation after the captain waited at the pickup',
        ]);

        $driverUserId = (int) ($ride->driver->user_id ?? 0);

        // The platform's half stays with the platform. The owner decides later whether to gift it
        // to this rider (admin grant), so nothing is promised to the rider here.
        app(LedgerPostingService::class)->post("cancellation-fee-{$ride->id}", "Cancellation fee for ride #{$ride->booking_id}", [
            ['account' => "rider_receivable:{$riderUserId}", 'type' => 'asset', 'debit' => $fee, 'user_id' => $riderUserId],
            ['account' => "driver_earnings:{$driverUserId}", 'type' => 'liability', 'credit' => $driverShare, 'user_id' => $driverUserId ?: null],
            ['account' => PlatformCreditService::POOL, 'type' => 'liability', 'credit' => $credit],
        ], 'cancellation_fee', $ride->id);

        AuditLogService::log('cancellation_fee_charged', null, 'system', Ride::class, $ride->id, (float) $fee, [
            'rider_id' => $riderUserId,
            'driver_user_id' => $driverUserId,
            'driver_share' => (float) $driverShare,
            'platform_share' => (float) $credit,
            'rate' => $quote['rate'],
        ]);

        Notification::create([
            'type' => 'cancellation_fee', 'notifiable_type' => User::class, 'notifiable_id' => $riderUserId,
            'data' => [
                'ride_id' => $ride->id,
                'amount' => (float) $fee,
                'platform_share' => (float) $credit,
                'message' => "A cancellation fee of {$fee} EGP applies for ride #{$ride->booking_id}.",
            ],
        ]);

        if ($driverUserId) {
            Notification::create([
                'type' => 'cancellation_fee_earned', 'notifiable_type' => User::class, 'notifiable_id' => $driverUserId,
                'data' => ['ride_id' => $ride->id, 'amount' => (float) $driverShare, 'message' => "The rider cancelled after your wait. {$driverShare} EGP is yours."],
            ]);
        }

        return $quote;
    }

    private function originalFarePiastres(Ride $ride): int
    {
        $fare = $ride->agreed_fare ?? $ride->estimated_fare ?? 0;

        return (int) round(((float) $fare) * 100);
    }
}
