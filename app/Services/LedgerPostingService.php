<?php

namespace App\Services;

use App\Models\JournalEntry;
use App\Models\LedgerAccount;
use Illuminate\Support\Facades\DB;

/**
 * Double-entry journal, added next to the existing per-user ledger (which is untouched).
 * Every entry must balance, is posted in one transaction and is idempotent by key.
 */
class LedgerPostingService
{
    public const TYPES = ['asset', 'liability', 'revenue', 'expense'];

    public function account(string $code, string $type, ?int $userId = null): LedgerAccount
    {
        return LedgerAccount::firstOrCreate(['code' => $code], ['type' => $type, 'user_id' => $userId]);
    }

    /** @param array<int,array{account:string,type:string,debit?:float|string,credit?:float|string,user_id?:int}> $lines */
    public function post(string $key, string $description, array $lines, ?string $refType = null, ?int $refId = null): JournalEntry
    {
        if (count($lines) < 2) {
            throw new \InvalidArgumentException('An entry needs at least two lines');
        }
        $debit = '0';
        $credit = '0';
        foreach ($lines as $l) {
            $d = (string) ($l['debit'] ?? 0);
            $c = (string) ($l['credit'] ?? 0);
            if (bccomp($d, '0', 2) < 0 || bccomp($c, '0', 2) < 0 || (bccomp($d, '0', 2) > 0 && bccomp($c, '0', 2) > 0)) {
                throw new \InvalidArgumentException('Each line is a debit or a credit, never negative');
            }
            $debit = bcadd($debit, $d, 2);
            $credit = bcadd($credit, $c, 2);
        }
        if (bccomp($debit, $credit, 2) !== 0) {
            throw new \InvalidArgumentException('Entry does not balance');
        }

        return DB::transaction(function () use ($key, $description, $lines, $refType, $refId) {
            if ($existing = JournalEntry::where('idempotency_key', $key)->first()) {
                return $existing;
            }
            $entry = JournalEntry::create([
                'idempotency_key' => $key, 'description' => $description,
                'reference_type' => $refType, 'reference_id' => $refId,
            ]);
            foreach ($lines as $l) {
                $acc = $this->account($l['account'], $l['type'], $l['user_id'] ?? null);
                $entry->lines()->create([
                    'ledger_account_id' => $acc->id,
                    'debit' => $l['debit'] ?? 0, 'credit' => $l['credit'] ?? 0,
                ]);
            }

            return $entry;
        });
    }

    /** Trial balance: totals must match, so the books reconcile. */
    public function trialBalance(): array
    {
        $rows = DB::table('journal_lines as l')->join('ledger_accounts as a', 'a.id', '=', 'l.ledger_account_id')
            ->groupBy('a.code', 'a.type')->orderBy('a.code')
            ->selectRaw('a.code, a.type, SUM(l.debit) as debit, SUM(l.credit) as credit')->get();
        $d = '0';
        $c = '0';
        foreach ($rows as $r) {
            $d = bcadd($d, (string) $r->debit, 2);
            $c = bcadd($c, (string) $r->credit, 2);
        }

        return [
            'accounts' => $rows->map(function ($r) {
                $types = config('arabic_labels.ledger_types', []);
                $accounts = config('arabic_labels.ledger_accounts', []);
                $parts = explode(':', (string) $r->code);
                $label = $accounts[$parts[0]] ?? null;
                if ($label !== null && isset($parts[1])) {
                    $label .= ':'.$parts[1];
                }

                return [
                    'code' => $r->code,
                    'type' => $r->type,
                    // Arabic labels for the admin screen; the code and type above are untouched.
                    'label_ar' => $label,
                    'type_ar' => $types[$r->type] ?? null,
                    'debit' => (float) $r->debit,
                    'credit' => (float) $r->credit,
                ];
            })->all(),
            'total_debit' => (float) $d, 'total_credit' => (float) $c, 'balanced' => bccomp($d, $c, 2) === 0,
        ];
    }
}
