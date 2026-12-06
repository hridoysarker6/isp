<?php

declare(strict_types=1);

namespace App\Domain\Payments;

use App\Domain\Billing\BusinessClock;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use Illuminate\Support\Facades\DB;

/**
 * Compares the provider's own statement (CSV: trx_id, amount, date) with what the SMS path told us (docs/11 §১০).
 * A matching line becomes "verified"; a line we never heard about is added as unmatched money; our own entries
 * that the statement does not show are reported as suspicious.
 */
final class StatementReconciler
{
    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly BusinessClock $clock,
    ) {}

    /** @return array{verified: int, added: int, amount_mismatch: list<string>, not_on_statement: list<string>} */
    public function import(int $actorId, int $moneyAccountId, string $provider, string $csv): array
    {
        $this->authorizer->ensure($actorId, 'reconcile.import_statement');
        $db = DB::connection('tenant');
        $db->table('money_accounts')->where('id', $moneyAccountId)->first() ?? throw new PermissionException('Unknown money account.');
        $lines = preg_split('/\r\n|\n|\r/', trim($csv)) ?: [];
        $seen = [];
        $out = ['verified' => 0, 'added' => 0, 'amount_mismatch' => [], 'not_on_statement' => []];
        $first = '';
        $last = '';
        foreach ($lines as $i => $line) {
            $cols = array_map(fn (?string $v): string => trim((string) $v), str_getcsv($line));
            if (count($cols) < 3 || ($i === 0 && ! preg_match('/\d/', $cols[1]))) {
                continue; // header or junk
            }
            [$trx, $amountText, $date] = [strtoupper($cols[0]), $cols[1], $cols[2]];
            $amount = SmsParser::minor($amountText);
            if ($trx === '' || $amount <= 0) {
                continue;
            }
            $seen[$trx] = true;
            $first = $first === '' || $date < $first ? $date : $first;
            $last = $last === '' || $date > $last ? $date : $last;
            $row = $db->table('incoming_payments')->where('provider', $provider)->where('trx_id', $trx)->first();
            if ($row === null) {
                $db->table('incoming_payments')->insert(['provider' => $provider, 'trx_id' => $trx, 'amount_minor' => $amount, 'received_at' => $date.' 00:00:00', 'source' => 'statement',
                    'status' => 'unmatched', 'money_account_id' => $moneyAccountId, 'chain_status' => 'unknown', 'verified_at' => $this->clock->nowUtc(), 'verification_source' => 'statement',
                    'created_at' => $this->clock->nowUtc()]);
                $out['added']++;

                continue;
            }
            if ((int) $row->amount_minor !== $amount) {
                $out['amount_mismatch'][] = $trx;

                continue;
            }
            $db->table('incoming_payments')->where('id', $row->id)->update(['verified_at' => $this->clock->nowUtc(), 'verification_source' => 'statement']);
            $out['verified']++;
        }
        if ($first !== '') {
            $known = $db->table('incoming_payments')->where('provider', $provider)->where('money_account_id', $moneyAccountId)->where('source', 'sms_forward')
                ->whereNotIn('status', ['rejected', 'duplicate'])->whereBetween('received_at', [$first.' 00:00:00', $last.' 23:59:59'])->pluck('trx_id');
            foreach ($known as $t) {
                if (! isset($seen[strtoupper((string) $t)])) {
                    $out['not_on_statement'][] = (string) $t;
                }
            }
        }
        $this->audit->record($actorId, 'statement.imported', 'allowed', 'money_account', $moneyAccountId, meta: ['verified' => $out['verified'], 'added' => $out['added'],
            'mismatch' => count($out['amount_mismatch']), 'missing' => count($out['not_on_statement'])]);

        return $out;
    }
}
