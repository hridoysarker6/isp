<?php

declare(strict_types=1);

namespace App\Domain\Ledger;

use App\Domain\Ledger\Dto\JournalData;
use App\Domain\Ledger\Dto\JournalLineData;
use App\Domain\Ledger\Models\Journal;
use App\Domain\Ledger\Models\JournalLine;
use App\Domain\Ledger\Models\LedgerAccount;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Psr\Clock\ClockInterface;

/**
 * The only writer of journals. Must be called inside the originating business
 * transaction (CLAUDE.md); it only adds a savepoint so a duplicate key rolls back cleanly.
 */
final class LedgerService
{
    public function __construct(private readonly ClockInterface $clock) {}

    public function post(JournalData $data): Journal
    {
        $db = DB::connection('tenant');
        if ($db->transactionLevel() < 1) {
            throw new LedgerException('Ledger postings must run inside the originating DB transaction.');
        }

        if (($existing = $this->findByKey($data)) !== null) {
            return $existing;
        }

        $accounts = $this->resolveAccounts($data);
        $this->assertBalanced($data);

        try {
            $journal = $db->transaction(fn (): Journal => $this->insert($data, $accounts));
        } catch (UniqueConstraintViolationException) {
            // Savepoint rolled back; lost a race with the same key; the winner's journal is the answer.
            return $this->findByKey($data) ?? throw new LedgerException('Idempotency conflict.');
        }

        return $journal;
    }

    /** Posts the mirror image of a journal. A journal can be reversed once. */
    public function reverse(Journal $journal, string $idempotencyKey, ?string $memo = null, ?int $createdBy = null): Journal
    {
        $done = Journal::query()->where('reversal_of', $journal->id)->first();
        if ($done !== null) {
            if ($done->idempotency_key === $idempotencyKey) {
                return $done;
            }
            throw new LedgerException("Journal {$journal->id} is already reversed.");
        }

        $codes = LedgerAccount::query()->pluck('code', 'id');
        /** @var list<JournalLineData> $lines */
        $lines = $journal->lines()->get()->map(fn (JournalLine $l): JournalLineData => new JournalLineData(
            accountCode: (string) $codes[$l->getAttribute('account_id')],
            debit: Money::ofMinor((int) $l->getAttribute('credit_minor')),
            credit: Money::ofMinor((int) $l->getAttribute('debit_minor')),
            partyType: $l->getAttribute('party_type'),
            partyId: $l->getAttribute('party_id') === null ? null : (int) $l->getAttribute('party_id'),
            connectionId: $l->getAttribute('connection_id') === null ? null : (int) $l->getAttribute('connection_id'),
        ))->values()->all();

        return $this->post(new JournalData(
            type: 'reversal',
            businessDate: CarbonImmutable::instance($this->clock->now()),
            idempotencyKey: $idempotencyKey,
            lines: $lines,
            refType: 'journal',
            refId: $journal->id,
            memo: $memo,
            createdBy: $createdBy,
            reversalOf: $journal->id,
        ));
    }

    /** Same as reverse(), for callers that only hold the journal id. @return int the reversal journal id */
    public function reverseById(int $journalId, string $idempotencyKey, ?string $memo = null, ?int $createdBy = null): int
    {
        return $this->reverse(Journal::query()->findOrFail($journalId), $idempotencyKey, $memo, $createdBy)->id;
    }

    private function findByKey(JournalData $data): ?Journal
    {
        $existing = Journal::query()->where('idempotency_key', $data->idempotencyKey)->first();
        if ($existing === null) {
            return null;
        }
        if ($existing->payload_hash !== $data->fingerprint()) {
            throw new LedgerException("Idempotency key '{$data->idempotencyKey}' was already used for a different journal.");
        }

        return $existing;
    }

    /** @return array<string, LedgerAccount> */
    private function resolveAccounts(JournalData $data): array
    {
        if (count($data->lines) < 2) {
            throw new LedgerException('A journal needs at least two lines.');
        }

        $codes = array_values(array_unique(array_map(fn (JournalLineData $l): string => $l->accountCode, $data->lines)));
        $accounts = LedgerAccount::query()->whereIn('code', $codes)->get()->keyBy('code')->all();

        foreach ($data->lines as $line) {
            $account = $accounts[$line->accountCode] ?? throw new LedgerException("Unknown ledger account '{$line->accountCode}'.");
            if ($account->party_type === null && ($line->partyType !== null || $line->partyId !== null)) {
                throw new LedgerException("Account {$account->code} does not take a party.");
            }
            if ($account->party_type !== null && ($line->partyType !== $account->party_type || $line->partyId === null)) {
                throw new LedgerException("Account {$account->code} needs a {$account->party_type} party.");
            }
        }

        return $accounts;
    }

    private function assertBalanced(JournalData $data): void
    {
        $debit = Money::zero();
        $credit = Money::zero();
        foreach ($data->lines as $line) {
            $debit = $debit->plus($line->debit);
            $credit = $credit->plus($line->credit);
        }
        if (! $debit->equals($credit)) {
            throw new LedgerException("Journal is not balanced: debit {$debit->minor} != credit {$credit->minor}.");
        }
    }

    /** @param  array<string, LedgerAccount>  $accounts */
    private function insert(JournalData $data, array $accounts): Journal
    {
        $now = $this->clock->now();
        $journal = Journal::query()->create([
            'uuid' => (string) Str::uuid(),
            'type' => $data->type,
            'posted_at' => $now->setTimezone(new \DateTimeZone('UTC')),
            'business_date' => $data->businessDate->toDateString(),
            'ref_type' => $data->refType,
            'ref_id' => $data->refId,
            'idempotency_key' => $data->idempotencyKey,
            'payload_hash' => $data->fingerprint(),
            'reversal_of' => $data->reversalOf,
            'memo' => $data->memo,
            'created_by' => $data->createdBy,
        ]);

        // Sorted so concurrent journals touch party rows in the same order (no deadlocks).
        $deltas = [];
        foreach ($data->lines as $line) {
            $account = $accounts[$line->accountCode];
            $journal->lines()->create([
                'account_id' => $account->id,
                'party_type' => $line->partyType,
                'party_id' => $line->partyId,
                'debit_minor' => $line->debit->minor,
                'credit_minor' => $line->credit->minor,
                'connection_id' => $line->connectionId,
            ]);

            if ($line->partyType !== null) {
                $signed = $line->debit->minor - $line->credit->minor;
                $delta = $account->isDebitNormal() ? $signed : -$signed;
                $key = sprintf('%010d|%s|%020d', $account->id, $line->partyType, $line->partyId);
                $deltas[$key] = [$account->id, $line->partyType, $line->partyId, ($deltas[$key][3] ?? 0) + $delta];
            }
        }

        ksort($deltas);
        foreach ($deltas as [$accountId, $partyType, $partyId, $delta]) {
            DB::connection('tenant')->statement(
                'INSERT INTO party_balances (account_id, party_type, party_id, balance_minor, last_journal_id, updated_at) VALUES (?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE balance_minor = balance_minor + VALUES(balance_minor), last_journal_id = VALUES(last_journal_id), updated_at = VALUES(updated_at)',
                [$accountId, $partyType, $partyId, $delta, $journal->id, $now->format('Y-m-d H:i:s')],
            );
        }

        return $journal;
    }
}
