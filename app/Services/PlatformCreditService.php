<?php

namespace App\Services;

use App\Models\Notification;
use App\Models\RiderCredit;
use App\Models\User;
use App\Services\Settings\PlatformSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The platform's share of cancellation fees, and the owner's power to give it away.
 *
 * The owner's rule: the fee is split 5% to the captain and 5% to the platform, and the platform's
 * half stays with the platform. It is the owner who decides, later and case by case, whether to turn
 * some of it into a gift for a rider. So the half is booked as a platform balance (a liability of
 * the platform towards nobody yet), and only an explicit admin grant moves it to a rider's credit.
 *
 * Everything is in piastres (1 EGP = 100 piastres) and every movement is a journal entry with its
 * own idempotency key, so the pool can always be rebuilt from the books.
 */
class PlatformCreditService
{
    /** Where the platform's half of every cancellation fee is kept. */
    public const POOL = 'platform_cancellation_pool';

    /** Sources a rider credit can name. */
    public const SOURCE_FEE = 'cancellation_fee_gift';

    public const SOURCE_MANUAL = 'admin_gift';

    /**
     * What the platform holds from cancellation fees, in piastres: credits minus debits on the pool.
     */
    public function poolBalancePiastres(): int
    {
        $row = DB::table('journal_lines as l')
            ->join('ledger_accounts as a', 'a.id', '=', 'l.ledger_account_id')
            ->where('a.code', self::POOL)
            ->selectRaw('COALESCE(SUM(l.credit), 0) AS credit, COALESCE(SUM(l.debit), 0) AS debit')
            ->first();

        return (int) round(((float) ($row->credit ?? 0) - (float) ($row->debit ?? 0)) * 100);
    }

    /**
     * The log the owner asked for: what came in, what was given away, and what is left.
     *
     * @return array{collected: float, granted: float, balance: float, piastres: array<string,int>, fees_counted: int, grants_counted: int}
     */
    public function poolSummary(): array
    {
        $credit = (float) DB::table('journal_lines as l')
            ->join('ledger_accounts as a', 'a.id', '=', 'l.ledger_account_id')
            ->where('a.code', self::POOL)->sum('l.credit');
        $debit = (float) DB::table('journal_lines as l')
            ->join('ledger_accounts as a', 'a.id', '=', 'l.ledger_account_id')
            ->where('a.code', self::POOL)->sum('l.debit');

        $collected = (int) round($credit * 100);
        $granted = (int) round($debit * 100);

        return [
            'collected' => round($collected / 100, 2),
            'granted' => round($granted / 100, 2),
            'balance' => round(($collected - $granted) / 100, 2),
            'piastres' => ['collected' => $collected, 'granted' => $granted, 'balance' => $collected - $granted],
            'fees_counted' => (int) DB::table('journal_entries')->where('idempotency_key', 'like', 'cancellation-fee-%')->count(),
            'grants_counted' => (int) RiderCredit::whereIn('source', [self::SOURCE_FEE, self::SOURCE_MANUAL])->count(),
        ];
    }

    /**
     * Turn part of the platform's cancellation-fee balance into a rider's credit.
     *
     * @param  string  $source  self::SOURCE_FEE (from the fee pool) or self::SOURCE_MANUAL
     * @return array{ok: bool, message: string, credit?: RiderCredit, piastres?: array<string,int>}
     */
    public function grant(int $userId, int $piastres, string $source, ?int $sourceId, ?string $note, ?int $adminId): array
    {
        if ($piastres <= 0) {
            return ['ok' => false, 'message' => 'The amount must be more than zero.'];
        }

        $fromPool = $source === self::SOURCE_FEE;
        $available = $this->poolBalancePiastres();
        if ($fromPool && $piastres > $available) {
            return ['ok' => false, 'message' => 'The platform balance is not enough for that gift.'];
        }

        $amount = number_format($piastres / 100, 2, '.', '');
        $key = $sourceId !== null
            ? "credit-grant-{$source}-{$sourceId}-{$userId}"
            : 'credit-grant-manual-'.Str::uuid();

        return DB::transaction(function () use ($userId, $piastres, $amount, $source, $sourceId, $note, $adminId, $fromPool, $key) {
            $credit = RiderCredit::create([
                'user_id' => $userId,
                'amount' => $amount,
                'source' => $source,
                'source_id' => $sourceId,
                'note' => $note ?: ($fromPool ? 'Gift from the platform cancellation-fee balance' : 'Gift from the platform'),
            ]);

            $lines = [
                ['account' => "rider_credit:{$userId}", 'type' => 'liability', 'credit' => $amount, 'user_id' => $userId],
            ];
            if ($fromPool) {
                // The platform's own balance goes down: money it was holding is now the rider's.
                $lines[] = ['account' => self::POOL, 'type' => 'liability', 'debit' => $amount];
            } else {
                // A gift straight from the platform's pocket, not from the fee balance.
                $lines[] = ['account' => 'platform_gifts', 'type' => 'expense', 'debit' => $amount];
            }
            app(LedgerPostingService::class)->post($key, 'Rider credit granted', $lines, 'rider_credit', $credit->id);

            AuditLogService::log('rider_credit_granted', $adminId, 'admin', RiderCredit::class, $credit->id, (float) $amount, [
                'rider_user_id' => $userId,
                'source' => $source,
                'source_id' => $sourceId,
                'from_pool' => $fromPool,
            ]);

            Notification::create([
                'type' => 'rider_credit_granted', 'notifiable_type' => User::class, 'notifiable_id' => $userId,
                'data' => [
                    'amount' => (float) $amount,
                    'message' => "{$amount} EGP was added to your balance as credit. It comes off your next ride.",
                ],
            ]);

            return ['ok' => true, 'message' => 'Credit granted.', 'credit' => $credit, 'piastres' => ['amount' => $piastres, 'pool_before' => $this->poolBalancePiastres() + ($fromPool ? $piastres : 0)]];
        });
    }

    /** The rate the owner set, for the admin screen. */
    public function rate(): float
    {
        return max(0.0, min(50.0, PlatformSettings::float('cancellation_fee_rate')));
    }
}
