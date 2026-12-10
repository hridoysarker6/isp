<?php

declare(strict_types=1);

namespace App\Domain\Migration;

use App\Domain\Billing\BusinessClock;
use App\Domain\Billing\Wallets;
use App\Domain\Core\NumberSequences;
use App\Domain\Ledger\Dto\JournalData;
use App\Domain\Ledger\Dto\JournalLineData as L;
use App\Domain\Ledger\LedgerService;
use App\Domain\Ledger\Models\Journal;
use App\Domain\Ledger\Money;
use App\Domain\OperatingMode\OperatingModeService;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Sms\SmsGatewayAccount;
use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * T0-ক of the cut-over runbook (docs/07 §১০): the one moment the old software's dues and advances become real ledger money,
 * and the ISP goes live. Done once for the whole ISP. Nothing here touches a router, and no customer is sent an SMS.
 */
final class FinancialCutover
{
    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly MigrationParity $parity,
        private readonly LedgerService $ledger,
        private readonly NumberSequences $numbers,
        private readonly BusinessClock $clock,
        private readonly Wallets $wallets,
        private readonly OperatingModeService $mode,
        private readonly SmsGatewayAccount $sms,
        private readonly TenantContext $context,
    ) {}

    /**
     * The go / no-go list. A "block" item stops the button; a "warn" item is shown but does not.
     *
     * @return array{state: string, items: list<array{key: string, ok: bool, level: string, detail: string}>, can_run: bool, done: ?array<string, mixed>}
     */
    public function readiness(int $actorId): array
    {
        $this->authorizer->ensure($actorId, 'migration.run', readOnly: true);
        $db = DB::connection('tenant');
        $report = $this->parity->report($actorId);
        $done = $db->table('migration_cutover')->where('id', 1)->first();
        $state = $done === null ? 'before' : (string) $done->status;
        $pending = $db->table('migration_batches')->whereIn('status', ['uploaded', 'checked'])->count();
        $mode = $this->context->current()->operatingMode;

        $items = [
            ['key' => 'data_imported', 'ok' => $report['has_data'], 'level' => 'block', 'detail' => $report['batches'].' batch'],
            ['key' => 'money_matches', 'ok' => $report['counts_ok'], 'level' => 'block', 'detail' => ''],
            ['key' => 'billing_parity', 'ok' => $report['billing_ok'], 'level' => 'block', 'detail' => $report['differ_percent'].'% / '.$report['tolerance_percent'].'%'],
            ['key' => 'sms_tested', 'ok' => $this->sms->runtime() !== null, 'level' => 'block', 'detail' => ''],
            ['key' => 'no_pending_files', 'ok' => $pending === 0, 'level' => 'warn', 'detail' => (string) $pending],
            ['key' => 'in_shadow', 'ok' => $mode === 'shadow', 'level' => 'block', 'detail' => $mode],
            ['key' => 'not_done_before', 'ok' => $state === 'before', 'level' => 'block', 'detail' => $state],
        ];
        $blocked = array_filter($items, fn (array $i): bool => ! $i['ok'] && $i['level'] === 'block');

        return ['state' => $state, 'items' => $items, 'can_run' => $blocked === [], 'done' => $done === null ? null : (array) $done];
    }

    /**
     * Turns every legacy balance into ledger money and switches the ISP to live. $confirmCustomers must equal the number of
     * customers that will get an entry, so nobody presses the button on a number they did not look at.
     *
     * @return array{due_customers: int, due_minor: int, advance_customers: int, advance_minor: int}
     */
    public function execute(int $actorId, string $cutoffDate, int $dueInDays, int $confirmCustomers): array
    {
        $this->authorizer->ensure($actorId, 'migration.run');
        $this->authorizer->ensure($actorId, 'settings.security'); // password again; the same gate as going live
        try {
            $cutoff = preg_match('/^\d{4}-\d{2}-\d{2}$/', $cutoffDate) === 1 ? CarbonImmutable::parse($cutoffDate, 'UTC')->startOfDay() : null;
        } catch (InvalidFormatException) {
            $cutoff = null; // 2026-13-45 looks like a date but is not one
        }
        if ($cutoff === null || $cutoff->format('Y-m-d') !== $cutoffDate) {
            throw new MigrationException('Give the cut-off date as year-month-day.');
        }
        if ($cutoff->greaterThan($this->clock->today()->addDay())) {
            throw new MigrationException('The cut-off date cannot be in the future.');
        }
        if ($dueInDays < 0 || $dueInDays > 60) {
            throw new MigrationException('Days to pay must be between 0 and 60.');
        }
        $ready = $this->readiness($actorId);
        if (! $ready['can_run']) {
            throw new MigrationException('Some checks are not green yet.');
        }

        $db = DB::connection('tenant');
        $ids = $db->table('migration_batches')->where('status', 'committed')->pluck('id')->all();
        $balances = $db->table('migration_balances')->whereIn('batch_id', $ids)->where('amount_minor', '!=', 0)->orderBy('customer_id')->get();
        if ($balances->count() !== $confirmCustomers) {
            throw new MigrationException('The number you typed ('.$confirmCustomers.') is not the number of customers with a balance ('.$balances->count().').');
        }

        $tot = ['due_customers' => 0, 'due_minor' => 0, 'advance_customers' => 0, 'advance_minor' => 0];
        $db->transaction(function () use ($db, $balances, $cutoff, $dueInDays, $actorId, &$tot): void {
            $now = $this->clock->nowUtc();
            foreach ($balances as $b) {
                $cid = (int) $b->customer_id;
                $amount = (int) $b->amount_minor;
                if ($amount > 0) {
                    $conn = $db->table('connections')->where('customer_id', $cid)->orderBy('id')->value('id');
                    $invoiceId = (int) $db->table('invoices')->insertGetId([
                        'uuid' => (string) Str::uuid(), 'invoice_no' => $this->numbers->next('invoice'), 'customer_id' => $cid, 'billing_mode' => 'per_connection',
                        'connection_id' => $conn, 'type' => 'opening', 'issue_date' => $cutoff->toDateString(), 'due_date' => $cutoff->addDays($dueInDays)->toDateString(),
                        'subtotal_minor' => $amount, 'total_minor' => $amount, 'status' => 'issued', 'revenue_recognized_at' => $cutoff->toDateString(),
                        'created_by' => $actorId, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $db->table('invoice_items')->insert(['invoice_id' => $invoiceId, 'connection_id' => $conn, 'kind' => 'adjustment', 'description' => 'Balance brought forward',
                        'qty' => 1, 'unit_minor' => $amount, 'amount_minor' => $amount, 'vat_applicable' => false]);
                    $journal = $this->ledger->post(new JournalData('opening_balance', $cutoff, "opening:{$cid}", [
                        L::debit('AR_CUSTOMER', Money::ofMinor($amount), 'customer', $cid, $conn === null ? null : (int) $conn),
                        L::credit('OPENING_BALANCE_EQUITY', Money::ofMinor($amount)),
                    ], 'invoice', $invoiceId, 'Balance brought forward from the old software', $actorId));
                    $db->table('invoices')->where('id', $invoiceId)->update(['journal_id' => $journal->id]);
                    $db->table('migration_cutover_entries')->insert(['customer_id' => $cid, 'kind' => 'due', 'amount_minor' => $amount, 'journal_id' => $journal->id, 'invoice_id' => $invoiceId]);
                    $tot['due_customers']++;
                    $tot['due_minor'] += $amount;
                } else {
                    $advance = -$amount;
                    $journal = $this->ledger->post(new JournalData('opening_balance', $cutoff, "opening:{$cid}", [
                        L::debit('OPENING_BALANCE_EQUITY', Money::ofMinor($advance)),
                        L::credit('CUSTOMER_WALLET', Money::ofMinor($advance), 'customer', $cid),
                    ], 'customer', $cid, 'Advance brought forward from the old software', $actorId));
                    $db->table('migration_cutover_entries')->insert(['customer_id' => $cid, 'kind' => 'advance', 'amount_minor' => $advance, 'journal_id' => $journal->id, 'invoice_id' => null]);
                    $tot['advance_customers']++;
                    $tot['advance_minor'] += $advance;
                }
            }
            $db->table('migration_cutover')->insert([
                'id' => 1, 'status' => 'done', 'cutoff_date' => $cutoff->toDateString(), 'due_in_days' => $dueInDays, 'due_customers' => $tot['due_customers'], 'due_minor' => $tot['due_minor'],
                'advance_customers' => $tot['advance_customers'], 'advance_minor' => $tot['advance_minor'], 'executed_by' => $actorId, 'executed_at' => $now,
            ]);
        });
        $this->audit->record($actorId, 'migration.financial_cutover', 'allowed', 'tenant', null, meta: $tot + ['cutoff' => $cutoffDate]);
        $this->mode->set($actorId, 'live');

        return $tot;
    }

    /**
     * Takes the opening balances back out by reversal (nothing is deleted) and returns the ISP to shadow. Refused once a
     * customer has paid against, or spent from, what the cut-over wrote: those payments must be reversed first.
     */
    public function rollback(int $actorId, string $reason): int
    {
        $this->authorizer->ensure($actorId, 'migration.run');
        $this->authorizer->ensure($actorId, 'settings.security');
        $reason = trim($reason);
        if ($reason === '') {
            throw new MigrationException('Say why you are going back.');
        }
        $db = DB::connection('tenant');
        $cut = $db->table('migration_cutover')->where('id', 1)->first();
        if ($cut === null || $cut->status !== 'done') {
            throw new MigrationException('There is no cut-over to undo.');
        }
        $entries = $db->table('migration_cutover_entries')->get();
        $blocked = 0;
        foreach ($entries as $e) {
            if ($e->kind === 'due') {
                $inv = $db->table('invoices')->where('id', $e->invoice_id)->first();
                $blocked += $inv === null || (int) $inv->paid_minor !== 0 || (int) $inv->credited_minor !== 0 || (int) $inv->written_off_minor !== 0 || $inv->status !== 'issued' ? 1 : 0;
            } else {
                $blocked += $this->wallets->balance((int) $e->customer_id) < (int) $e->amount_minor ? 1 : 0;
            }
        }
        if ($blocked > 0) {
            throw new MigrationException("{$blocked} customers have already paid or spent from their opening balance. Reverse those payments first.");
        }

        $db->transaction(function () use ($db, $entries, $actorId, $reason): void {
            foreach ($entries as $e) {
                $journal = Journal::query()->whereKey($e->journal_id)->firstOrFail();
                $this->ledger->reverse($journal, "opening-undo:{$e->customer_id}", 'Cut-over undone: '.$reason, $actorId);
                if ($e->invoice_id !== null) {
                    $db->table('invoices')->where('id', $e->invoice_id)->update(['status' => 'void', 'void_reason' => 'Cut-over undone', 'voided_by' => $actorId, 'updated_at' => $this->clock->nowUtc()]);
                }
            }
            $db->table('migration_cutover')->where('id', 1)->update(['status' => 'rolled_back', 'rolled_back_by' => $actorId, 'rolled_back_at' => $this->clock->nowUtc(), 'rollback_reason' => mb_substr($reason, 0, 255)]);
            $db->table('migration_cutover_entries')->delete();
        });
        $this->audit->record($actorId, 'migration.financial_cutover_undone', 'allowed', 'tenant', null, meta: ['reason' => mb_substr($reason, 0, 255), 'customers' => $entries->count()]);
        $this->mode->set($actorId, 'shadow');

        return $entries->count();
    }
}
