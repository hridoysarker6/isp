<?php

declare(strict_types=1);

namespace App\Domain\Ledger;

use Illuminate\Support\Facades\DB;

/** Nightly invariant checks (docs/08 invariants 1 and 3). */
final class LedgerVerifier
{
    /** @return list<int> ids of journals whose debit and credit totals differ */
    public function unbalancedJournals(): array
    {
        $ids = DB::connection('tenant')->table('journal_lines')
            ->select('journal_id')
            ->groupBy('journal_id')
            ->havingRaw('SUM(debit_minor) <> SUM(credit_minor)')
            ->pluck('journal_id');

        return array_values(array_map(fn (mixed $id): int => (int) $id, $ids->all()));
    }

    /** @return list<array{account_id: int, party_type: string, party_id: int, cached: int, actual: int}> */
    public function partyBalanceMismatches(): array
    {
        $rows = DB::connection('tenant')->select(<<<'SQL'
            SELECT k.account_id, k.party_type, k.party_id, COALESCE(pb.balance_minor, 0) AS cached, k.actual
            FROM (
                SELECT jl.account_id, jl.party_type, jl.party_id,
                       SUM(CASE WHEN a.type IN ('asset','expense') THEN jl.debit_minor - jl.credit_minor ELSE jl.credit_minor - jl.debit_minor END) AS actual
                FROM journal_lines jl JOIN ledger_accounts a ON a.id = jl.account_id
                WHERE jl.party_type IS NOT NULL
                GROUP BY jl.account_id, jl.party_type, jl.party_id
            ) k
            LEFT JOIN party_balances pb ON pb.account_id = k.account_id AND pb.party_type = k.party_type AND pb.party_id = k.party_id
            WHERE COALESCE(pb.balance_minor, 0) <> k.actual
            SQL);

        return array_values(array_map(fn ($r): array => [
            'account_id' => (int) $r->account_id, 'party_type' => (string) $r->party_type, 'party_id' => (int) $r->party_id,
            'cached' => (int) $r->cached, 'actual' => (int) $r->actual,
        ], $rows));
    }

    /** Σ debit − Σ credit over the whole ledger; must be 0. */
    public function totalImbalance(): int
    {
        $row = DB::connection('tenant')->table('journal_lines')->selectRaw('COALESCE(SUM(debit_minor) - SUM(credit_minor), 0) AS d')->first();

        return (int) ($row->d ?? 0);
    }
}
