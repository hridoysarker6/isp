<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use App\Domain\Core\NumberSequences;
use App\Domain\Events\Dto\EventData;
use App\Domain\Events\EventPublisher;
use App\Domain\Ledger\Dto\JournalData;
use App\Domain\Ledger\Dto\JournalLineData as L;
use App\Domain\Ledger\LedgerService;
use App\Domain\Ledger\Money;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use App\Domain\Settings\SettingsResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * Invoice lifecycle: generate, void, credit note, write-off, late fee (docs/10 §৪–§৬).
 * Every figure is integer poisha; every posting goes through LedgerService inside the same transaction.
 */
final class InvoiceService
{
    public function __construct(
        private readonly LedgerService $ledger,
        private readonly SettingsResolver $settings,
        private readonly NumberSequences $numbers,
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly EventPublisher $events,
        private readonly BusinessClock $clock,
        private readonly Wallets $wallets,
    ) {}

    /**
     * Bills one connection if it is due. Safe to run twice: the same period is never billed twice.
     *
     * @return int|null the new invoice id, or null when nothing was due
     */
    public function generateFor(int $connectionId, ?CarbonImmutable $today = null): ?int
    {
        $today ??= $this->clock->today();

        return DB::connection('tenant')->transaction(function () use ($connectionId, $today): ?int {
            $db = DB::connection('tenant');
            $conn = $db->table('connections')->where('id', $connectionId)->lockForUpdate()->first();
            if ($conn === null || $conn->status !== 'active' || ! in_array($conn->billing_type, ['prepaid_invoice', 'postpaid'], true)) {
                return null;
            }
            $policy = BillingPolicy::resolve($this->settings, $today);
            $activated = $conn->activated_at === null ? $today : $this->clock->dateOf((string) $conn->activated_at);
            $anchor = $conn->billing_cycle === 'anniversary' ? (int) ($conn->next_bill_date === null ? $activated->day : ($conn->billing_day ?? $activated->day)) : (int) ($conn->billing_day ?? 1);
            $from = $conn->next_bill_date === null ? $activated : CarbonImmutable::parse((string) $conn->next_bill_date);
            [$start, $end] = Cycle::periodContaining((string) $conn->billing_cycle, $anchor, $from);

            $atEnd = $conn->billing_type === 'postpaid' && $policy->postpaidInvoiceAt === 'cycle_end';
            $due = $atEnd ? $today->greaterThan($end) : $today->greaterThanOrEqualTo($start->subDays($policy->generateDaysBefore));
            if (! $due) {
                return null;
            }

            $key = "sub:conn:{$conn->id}:{$start->toDateString()}";
            $next = $end->addDay()->toDateString();
            $advance = fn () => $db->table('connections')->where('id', $conn->id)->update(['next_bill_date' => $next, 'billing_day' => $anchor, 'updated_at' => $this->clock->nowUtc()]);
            if ($db->table('invoice_items')->where('active_item_key', $key)->exists()) {
                $advance();

                return null;
            }

            $package = $db->table('packages')->where('id', $conn->package_id)->first() ?? throw new PermissionException('Package missing.');
            // a change booked for the next period is priced into that period's invoice (docs/10 §১০)
            $scheduled = $db->table('scheduled_package_changes')->where('connection_id', $conn->id)->where('status', 'scheduled')->where('effective_on', '<=', $start->toDateString())->orderBy('effective_on')->first();
            if ($scheduled !== null) {
                $package = $db->table('packages')->where('id', $scheduled->to_package_id)->first() ?? $package;
            }
            $price = $this->priceOn((int) $package->id, $start, (int) $package->price_minor);
            $amount = Pricing::prorate($price, $start, $end, $from->greaterThan($start) ? $from : $start, $policy);
            $items = [];
            if ($amount > 0) {
                $items[] = ['kind' => $amount === $price ? 'package' : 'proration', 'description' => "{$package->name} {$start->toDateString()} – {$end->toDateString()}",
                    'amount' => $amount, 'vat' => (bool) $package->vat_applicable, 'key' => $key, 'start' => $start, 'end' => $end];
            }
            $fee = 0;
            $feeKey = "fee:conn:{$conn->id}";
            if ((int) $conn->installation_fee_minor > 0 && ! $db->table('invoice_items')->where('active_item_key', $feeKey)->exists()) {
                $fee = (int) $conn->installation_fee_minor;
                $items[] = ['kind' => 'connection_fee', 'description' => 'Connection fee', 'amount' => $fee, 'vat' => $policy->vatRegistered, 'key' => $feeKey, 'start' => null, 'end' => null];
            }
            if ($items === []) {
                $advance(); // e.g. free_until_next_cycle: nothing to bill, but the cycle moves on

                return null;
            }

            $discount = $this->discountFor((int) $conn->customer_id, (int) $conn->id, $amount, $today);
            $dueDate = ($atEnd ? $end : $start)->addDays($policy->dueOffset);
            $id = $this->write((int) $conn->customer_id, (int) $conn->id, 'subscription', $start, $end, $today, $dueDate,
                $items, $discount, $policy, (string) $conn->billing_cycle, null);
            if ($scheduled !== null) {
                $db->table('scheduled_package_changes')->where('id', $scheduled->id)->update(['priced_invoice_id' => $id]);
            }
            $advance();

            return $id;
        });
    }

    /**
     * Bills every connection that is due. One customer failing never stops the others.
     *
     * @return array{created: int, failed: int}
     */
    public function generateAll(?CarbonImmutable $today = null): array
    {
        $today ??= $this->clock->today();
        $db = DB::connection('tenant');
        $key = "invoice-gen:{$today->toDateString()}";
        $db->table('billing_runs')->insertOrIgnore(['run_key' => $key, 'kind' => 'invoice-gen', 'status' => 'running', 'started_at' => $this->clock->nowUtc()]);
        $created = 0;
        $failed = [];
        $db->table('connections')->where('status', 'active')->whereIn('billing_type', ['prepaid_invoice', 'postpaid'])->orderBy('id')->pluck('id')->each(function ($id) use ($today, &$created, &$failed): void {
            try {
                if ($this->generateFor((int) $id, $today) !== null) {
                    $created++;
                }
            } catch (\Throwable $e) {
                $failed[(int) $id] = mb_substr($e->getMessage(), 0, 200);
            }
        });
        $db->table('billing_runs')->where('run_key', $key)->update(['status' => $failed === [] ? 'done' : 'failed', 'finished_at' => $this->clock->nowUtc(),
            'stats' => json_encode(['created' => $created, 'failed' => $failed], JSON_THROW_ON_ERROR)]);

        return ['created' => $created, 'failed' => count($failed)];
    }

    /**
     * Staff pressing "run billing now".
     *
     * @return array{created: int, failed: int}
     */
    public function generateNow(int $actorId): array
    {
        $this->authorizer->ensure($actorId, 'invoices.adjust');
        $result = $this->generateAll();
        $this->audit->record($actorId, 'billing.run_now', 'allowed', meta: $result);

        return $result;
    }

    /** One-off charge to a customer (equipment, adjustment). */
    public function issueManual(int $actorId, int $customerId, string $description, int $amountMinor, ?int $connectionId = null, bool $vat = false): int
    {
        $this->authorizer->ensure($actorId, 'invoices.adjust');
        if ($amountMinor <= 0) {
            throw new PermissionException('The amount must be more than zero.');
        }
        $today = $this->clock->today();

        return DB::connection('tenant')->transaction(function () use ($actorId, $customerId, $description, $amountMinor, $connectionId, $vat, $today): int {
            DB::connection('tenant')->table('customers')->where('id', $customerId)->lockForUpdate()->first() ?? throw new PermissionException('Unknown customer.');
            $policy = BillingPolicy::resolve($this->settings, $today);
            $items = [['kind' => 'adjustment', 'description' => $description, 'amount' => $amountMinor, 'vat' => $vat, 'key' => null, 'start' => null, 'end' => null]];

            return $this->write($customerId, $connectionId, 'adjustment', null, null, $today, $today->addDays($policy->dueOffset), $items, 0, $policy, 'calendar_month', $actorId);
        });
    }

    public function void(int $actorId, int $invoiceId, string $reason): void
    {
        $this->authorizer->ensure($actorId, 'invoices.void');
        DB::connection('tenant')->transaction(function () use ($actorId, $invoiceId, $reason): void {
            $db = DB::connection('tenant');
            $inv = $this->lock($invoiceId);
            if (! in_array($inv->status, ['issued', 'partial', 'paid'], true)) {
                throw new PermissionException('Only an issued invoice can be voided.');
            }
            if ((int) $inv->credited_minor > 0) {
                throw new PermissionException('An invoice with a credit note cannot be voided.');
            }
            if ($db->table('payment_allocations')->where('invoice_id', $invoiceId)->whereNull('reversed_at')->exists()) {
                throw new PermissionException('Reverse the payments on this invoice first.');
            }
            $now = $this->clock->nowUtc();
            foreach ($db->table('wallet_applications')->where('invoice_id', $invoiceId)->whereNull('reversed_at')->get() as $app) {
                $this->ledger->reverseById((int) $app->journal_id, "walletapply-void:{$app->id}", 'Invoice voided', $actorId);
                $db->table('wallet_applications')->where('id', $app->id)->update(['reversed_at' => $now]);
            }
            foreach ($db->table('revenue_schedule')->where('source_type', 'invoice')->where('source_id', $invoiceId)->whereNotNull('recognized_at')->whereNull('cancelled_at')->get() as $row) {
                $this->ledger->reverseById((int) $row->journal_id, "recognize-void:{$row->id}", 'Invoice voided', $actorId);
            }
            $db->table('revenue_schedule')->where('source_type', 'invoice')->where('source_id', $invoiceId)->update(['cancelled_at' => $now]);
            $this->ledger->reverseById((int) $inv->journal_id, "invoice-void:{$invoiceId}", 'Invoice voided', $actorId);
            $db->table('invoice_items')->where('invoice_id', $invoiceId)->update(['voided_at' => $now]);
            $db->table('invoices')->where('id', $invoiceId)->update(['status' => 'void', 'paid_minor' => 0, 'voided_by' => $actorId, 'void_reason' => mb_substr($reason, 0, 255), 'updated_at' => $now]);
            $this->audit->record($actorId, 'invoice.voided', 'allowed', 'invoice', $invoiceId, meta: ['reason' => $reason]);
        });
    }

    /** Reduces what the customer owes on an issued invoice without touching its amount (docs/10 §৬). */
    public function creditNote(int $actorId, int $invoiceId, int $amountMinor, string $reason): int
    {
        $this->authorizer->ensure($actorId, 'invoices.adjust', amount: $amountMinor);

        return DB::connection('tenant')->transaction(function () use ($actorId, $invoiceId, $amountMinor, $reason): int {
            $db = DB::connection('tenant');
            $inv = $this->lock($invoiceId);
            $outstanding = $this->outstanding($inv);
            if (! in_array($inv->status, ['issued', 'partial'], true) || $amountMinor <= 0 || $amountMinor > $outstanding) {
                throw new PermissionException('A credit note must be more than zero and no more than what is still owed.');
            }
            $vatShare = (int) $inv->total_minor === 0 ? 0 : Money::mulDivRoundInt($amountMinor, (int) $inv->vat_minor, (int) $inv->total_minor);
            $net = $amountMinor - $vatShare;
            $pending = $db->table('revenue_schedule')->where('source_type', 'invoice')->where('source_id', $invoiceId)->whereNull('recognized_at')->whereNull('cancelled_at')->first();
            $debit = match (true) {
                $pending !== null => 'UNEARNED_REVENUE',
                $inv->type === 'late_fee' => 'LATE_FEE_REVENUE',
                $inv->type === 'connection_fee' => 'REVENUE_CONNECTION_FEE',
                default => 'REVENUE_SUBSCRIPTION',
            };
            $lines = [L::credit('AR_CUSTOMER', Money::ofMinor($amountMinor), 'customer', (int) $inv->customer_id)];
            if ($net > 0) {
                $lines[] = L::debit($debit, Money::ofMinor($net));
            }
            if ($vatShare > 0) {
                $lines[] = L::debit('VAT_PAYABLE', Money::ofMinor($vatShare));
            }
            $noteId = (int) $db->table('credit_notes')->insertGetId(['invoice_id' => $invoiceId, 'amount_minor' => $amountMinor, 'vat_minor' => $vatShare,
                'reason' => mb_substr($reason, 0, 255), 'created_by' => $actorId, 'created_at' => $this->clock->nowUtc()]);
            $journalId = $this->ledger->post(new JournalData('adjustment', $this->clock->today(), "creditnote:{$noteId}", $lines, 'credit_note', $noteId, $reason, $actorId))->id;
            $db->table('credit_notes')->where('id', $noteId)->update(['journal_id' => $journalId]);
            if ($pending !== null && $net > 0) {
                $db->table('revenue_schedule')->where('id', $pending->id)->update(['amount_minor' => max((int) $pending->discount_minor, (int) $pending->amount_minor - $net)]);
            }
            $db->table('invoices')->where('id', $invoiceId)->update(['credited_minor' => (int) $inv->credited_minor + $amountMinor]);
            $this->settle($invoiceId);
            $this->audit->record($actorId, 'invoice.credit_note', 'allowed', 'invoice', $invoiceId, meta: ['amount_minor' => $amountMinor, 'reason' => $reason]);

            return $noteId;
        });
    }

    public function writeOff(int $actorId, int $invoiceId, string $reason): void
    {
        $this->authorizer->ensure($actorId, 'writeoff.approve');
        DB::connection('tenant')->transaction(function () use ($actorId, $invoiceId, $reason): void {
            $db = DB::connection('tenant');
            $inv = $this->lock($invoiceId);
            $out = $this->outstanding($inv);
            if (! in_array($inv->status, ['issued', 'partial'], true) || $out <= 0) {
                throw new PermissionException('Only an invoice with a balance can be written off.');
            }
            if ($db->table('revenue_schedule')->where('source_type', 'invoice')->where('source_id', $invoiceId)->whereNull('recognized_at')->whereNull('cancelled_at')->exists()) {
                throw new PermissionException('Revenue for this invoice is not earned yet; void it instead of writing it off.');
            }
            $this->ledger->post(new JournalData('adjustment', $this->clock->today(), "writeoff:{$invoiceId}", [
                L::debit('WRITE_OFF_EXPENSE', Money::ofMinor($out)),
                L::credit('AR_CUSTOMER', Money::ofMinor($out), 'customer', (int) $inv->customer_id),
            ], 'invoice', $invoiceId, $reason, $actorId));
            $db->table('invoices')->where('id', $invoiceId)->update(['written_off_minor' => (int) $inv->written_off_minor + $out]);
            $this->settle($invoiceId);
            $this->audit->record($actorId, 'invoice.written_off', 'allowed', 'invoice', $invoiceId, meta: ['amount_minor' => $out, 'reason' => $reason]);
        });
    }

    /** One late-fee invoice per overdue invoice, once (docs/10 §৫). @return int how many were created */
    public function applyLateFees(?CarbonImmutable $today = null): int
    {
        $today ??= $this->clock->today();
        if (! $this->settings->bool('billing.late_fee.enabled')) {
            return 0;
        }
        $after = $this->settings->int('billing.late_fee.after_days');
        $type = (string) $this->settings->get('billing.late_fee.type');
        $value = $this->settings->int('billing.late_fee.value');
        $withVat = $this->settings->bool('billing.late_fee.vat');
        $db = DB::connection('tenant');
        $count = 0;
        $candidates = $db->table('invoices')->whereIn('status', ['issued', 'partial'])->whereNotIn('type', ['late_fee', 'opening'])
            ->where('due_date', '<', $today->subDays($after)->toDateString())->orderBy('id')->get();
        foreach ($candidates as $inv) {
            $key = "latefee:{$inv->id}";
            if ($db->table('invoice_items')->where('item_key', $key)->exists()) {
                continue;
            }
            $out = $this->outstanding($inv);
            $fee = $type === 'fixed' ? $value : Pricing::scaled($out, $value, 100, 'nearest_1');
            if ($fee <= 0 || $out <= 0) {
                continue;
            }
            DB::connection('tenant')->transaction(function () use ($inv, $fee, $key, $today, $withVat): void {
                $policy = BillingPolicy::resolve($this->settings, $today);
                $items = [['kind' => 'late_fee', 'description' => "Late fee for {$inv->invoice_no}", 'amount' => $fee, 'vat' => $withVat, 'key' => $key, 'start' => null, 'end' => null]];
                $this->write((int) $inv->customer_id, $inv->connection_id === null ? null : (int) $inv->connection_id, 'late_fee', null, null, $today,
                    $today->addDays($policy->dueOffset), $items, 0, $policy, 'calendar_month', null);
            });
            $count++;
        }

        return $count;
    }

    /** Moves revenue from UNEARNED to earned on the day a service period starts (docs/10 §৮.১). @return int rows recognised */
    public function recognizeRevenue(?CarbonImmutable $today = null): int
    {
        $today ??= $this->clock->today();
        $db = DB::connection('tenant');
        $n = 0;
        $rows = $db->table('revenue_schedule')->where('recognize_on', '<=', $today->toDateString())->whereNull('recognized_at')->whereNull('cancelled_at')->orderBy('id')->get();
        foreach ($rows as $row) {
            DB::connection('tenant')->transaction(function () use ($row, $today): void {
                $db = DB::connection('tenant');
                $locked = $db->table('revenue_schedule')->where('id', $row->id)->whereNull('recognized_at')->whereNull('cancelled_at')->lockForUpdate()->first();
                if ($locked === null) {
                    return;
                }
                $lines = [L::debit('UNEARNED_REVENUE', Money::ofMinor((int) $row->amount_minor - (int) $row->discount_minor))];
                if ((int) $row->discount_minor > 0) {
                    $lines[] = L::debit('DISCOUNT_GIVEN', Money::ofMinor((int) $row->discount_minor));
                }
                $lines[] = L::credit('REVENUE_SUBSCRIPTION', Money::ofMinor((int) $row->amount_minor));
                $jid = $this->ledger->post(new JournalData('revenue_recognition', $today, "recognize:{$row->source_type}:{$row->source_id}:{$row->id}", $lines, $row->source_type, (int) $row->source_id))->id;
                $db->table('revenue_schedule')->where('id', $row->id)->update(['recognized_at' => $this->clock->nowUtc(), 'journal_id' => $jid]);
                if ($row->source_type === 'invoice') {
                    $db->table('invoices')->where('id', $row->source_id)->update(['revenue_recognized_at' => $today->toDateString()]);
                }
            });
            $n++;
        }

        return $n;
    }

    /** Recomputes status (and paid_until) from the amounts. Called after every payment, credit or write-off. */
    public function settle(int $invoiceId): void
    {
        $db = DB::connection('tenant');
        $inv = $db->table('invoices')->where('id', $invoiceId)->first() ?? throw new PermissionException('Unknown invoice.');
        if ($inv->status === 'void') {
            return;
        }
        $out = $this->outstanding($inv);
        $status = match (true) {
            $out <= 0 && (int) $inv->written_off_minor > 0 => 'written_off',
            $out <= 0 => 'paid',
            (int) $inv->paid_minor + (int) $inv->credited_minor > 0 => 'partial',
            default => 'issued',
        };
        $db->table('invoices')->where('id', $invoiceId)->update(['status' => $status, 'updated_at' => $this->clock->nowUtc()]);
        if ($status === 'paid' && $inv->connection_id !== null && $inv->period_end !== null && $inv->type === 'subscription') {
            $db->table('connections')->where('id', $inv->connection_id)->where(fn ($q) => $q->whereNull('paid_until')->orWhere('paid_until', '<', $inv->period_end))->update(['paid_until' => $inv->period_end]);
        }
    }

    public function outstanding(stdClass $inv): int
    {
        return (int) $inv->total_minor - (int) $inv->paid_minor - (int) $inv->credited_minor - (int) $inv->written_off_minor;
    }

    /** Applies wallet money to one invoice, up to what is owed. @return int amount applied */
    public function applyWallet(int $invoiceId): int
    {
        $db = DB::connection('tenant');
        $inv = $db->table('invoices')->where('id', $invoiceId)->lockForUpdate()->first() ?? throw new PermissionException('Unknown invoice.');
        if (! in_array($inv->status, ['issued', 'partial'], true)) {
            return 0;
        }
        $use = min($this->wallets->balance((int) $inv->customer_id), $this->outstanding($inv));
        if ($use <= 0) {
            return 0;
        }
        $appId = (int) $db->table('wallet_applications')->insertGetId(['customer_id' => $inv->customer_id, 'invoice_id' => $invoiceId, 'amount_minor' => $use, 'created_at' => $this->clock->nowUtc()]);
        $jid = $this->ledger->post(new JournalData('allocation', $this->clock->today(), "walletapply:{$appId}", [
            L::debit('CUSTOMER_WALLET', Money::ofMinor($use), 'customer', (int) $inv->customer_id),
            L::credit('AR_CUSTOMER', Money::ofMinor($use), 'customer', (int) $inv->customer_id),
        ], 'invoice', $invoiceId))->id;
        $db->table('wallet_applications')->where('id', $appId)->update(['journal_id' => $jid]);
        $db->table('invoices')->where('id', $invoiceId)->update(['paid_minor' => (int) $inv->paid_minor + $use]);
        $this->settle($invoiceId);

        return $use;
    }

    /**
     * @param  list<array{kind: string, description: string, amount: int, vat: bool, key: ?string, start: ?CarbonImmutable, end: ?CarbonImmutable}>  $items
     */
    private function write(int $customerId, ?int $connectionId, string $type, ?CarbonImmutable $start, ?CarbonImmutable $end, CarbonImmutable $today,
        CarbonImmutable $due, array $items, int $discount, BillingPolicy $p, string $cycle, ?int $actorId): int
    {
        $db = DB::connection('tenant');
        // Revenue buckets: subscription, connection fee, late fee, adjustment. Taxable amounts are tracked per bucket.
        $nets = ['sub' => 0, 'fee' => 0, 'late' => 0, 'adj' => 0];
        $taxableBy = ['sub' => 0, 'fee' => 0, 'late' => 0, 'adj' => 0];
        foreach ($items as $i) {
            $bucket = match ($i['kind']) {
                'connection_fee' => 'fee',
                'late_fee' => 'late',
                'adjustment' => 'adj',
                default => 'sub',
            };
            $nets[$bucket] += $i['amount'];
            if ($i['vat']) {
                $taxableBy[$bucket] += $i['amount'];
            }
        }
        $sub = $nets['sub'];
        $taxable = array_sum($taxableBy);
        $discount = min($discount, $sub);
        $vat = Pricing::vat(max(0, $taxable - min($discount, $taxableBy['sub'])), $p)['vat'];
        // Inclusive VAT sits inside the amounts: take it out of the revenue lines so debits equal credits.
        if ($vat > 0 && $p->vatMode === 'inclusive') {
            $names = array_keys(array_filter($taxableBy, fn (int $v): bool => $v > 0));
            $last = end($names);
            $left = $vat;
            foreach ($names as $name) {
                $share = $name === $last ? $left : Pricing::scaled($vat, $taxableBy[$name], $taxable, 'none');
                $left -= $share;
                $nets[$name] -= $share;
            }
        }
        [$subNet, $feeNet, $lateNet, $adjNet] = [$nets['sub'], $nets['fee'], $nets['late'], $nets['adj']];
        $revenueTotal = $subNet + $feeNet + $lateNet + $adjNet;
        $total = $revenueTotal - $discount + $vat;
        if ($total <= 0) {
            throw new PermissionException('An invoice must have a positive total.');
        }
        $unearned = $p->revenueRecognition === 'service_period' && $start !== null && $start->greaterThan($today) && $subNet > 0;

        $invoiceId = (int) $db->table('invoices')->insertGetId([
            'uuid' => (string) Str::uuid(), 'invoice_no' => $this->numbers->next('invoice'), 'customer_id' => $customerId, 'billing_mode' => 'per_connection',
            'connection_id' => $connectionId, 'type' => $type, 'period_start' => $start?->toDateString(), 'period_end' => $end?->toDateString(),
            'issue_date' => $today->toDateString(), 'due_date' => $due->toDateString(), 'subtotal_minor' => $revenueTotal, 'discount_minor' => $discount,
            'vat_minor' => $vat, 'total_minor' => $total, 'status' => 'issued', 'revenue_recognized_at' => $unearned ? null : $today->toDateString(),
            'policy_snapshot' => json_encode($p->snapshot() + ['cycle' => $cycle], JSON_THROW_ON_ERROR), 'created_by' => $actorId,
            'created_at' => $this->clock->nowUtc(), 'updated_at' => $this->clock->nowUtc(),
        ]);
        foreach ($items as $i) {
            $db->table('invoice_items')->insert([
                'invoice_id' => $invoiceId, 'connection_id' => $connectionId, 'kind' => $i['kind'], 'period_start' => $i['start']?->toDateString(), 'period_end' => $i['end']?->toDateString(),
                'description' => mb_substr($i['description'], 0, 255), 'qty' => 1, 'unit_minor' => $i['amount'], 'amount_minor' => $i['amount'], 'vat_applicable' => $i['vat'], 'item_key' => $i['key'],
            ]);
        }
        if ($discount > 0) {
            $db->table('invoice_items')->insert(['invoice_id' => $invoiceId, 'connection_id' => $connectionId, 'kind' => 'discount', 'description' => 'Discount',
                'qty' => 1, 'unit_minor' => -$discount, 'amount_minor' => -$discount, 'vat_applicable' => false]);
        }

        $lines = [L::debit('AR_CUSTOMER', Money::ofMinor($total), 'customer', $customerId, $connectionId)];
        if ($discount > 0 && ! $unearned) {
            $lines[] = L::debit('DISCOUNT_GIVEN', Money::ofMinor($discount));
        }
        $subCredit = $unearned ? $subNet - $discount : $subNet;
        if ($subCredit > 0) {
            $lines[] = L::credit($unearned ? 'UNEARNED_REVENUE' : 'REVENUE_SUBSCRIPTION', Money::ofMinor($subCredit));
        }
        if ($feeNet > 0) {
            $lines[] = L::credit('REVENUE_CONNECTION_FEE', Money::ofMinor($feeNet));
        }
        if ($lateNet > 0) {
            $lines[] = L::credit('LATE_FEE_REVENUE', Money::ofMinor($lateNet));
        }
        if ($adjNet > 0) {
            $lines[] = L::credit('REVENUE_SUBSCRIPTION', Money::ofMinor($adjNet));
        }
        if ($vat > 0) {
            $lines[] = L::credit('VAT_PAYABLE', Money::ofMinor($vat));
        }
        $journalId = $this->ledger->post(new JournalData('invoice', $today, "invoice:{$invoiceId}", $lines, 'invoice', $invoiceId, null, $actorId))->id;
        $db->table('invoices')->where('id', $invoiceId)->update(['journal_id' => $journalId]);
        if ($unearned) {
            $db->table('revenue_schedule')->insert(['source_type' => 'invoice', 'source_id' => $invoiceId, 'customer_id' => $customerId, 'recognize_on' => $start->toDateString(),
                'amount_minor' => $subNet, 'discount_minor' => $discount]);
        }

        $applied = $p->autoApplyWallet ? $this->applyWallet($invoiceId) : 0;
        $this->events->publish(new EventData('InvoiceIssued', 'invoice', $invoiceId, ['invoice_id' => $invoiceId, 'customer_id' => $customerId, 'total_minor' => $total,
            'due_date' => $due->toDateString(), 'wallet_applied_minor' => $applied], $actorId === null ? 'system' : 'user', $actorId === null ? null : (string) $actorId));

        return $invoiceId;
    }

    private function lock(int $invoiceId): stdClass
    {
        return DB::connection('tenant')->table('invoices')->where('id', $invoiceId)->lockForUpdate()->first() ?? throw new PermissionException('Unknown invoice.');
    }

    private function priceOn(int $packageId, CarbonImmutable $on, int $fallback): int
    {
        $row = DB::connection('tenant')->table('package_prices')->where('package_id', $packageId)->where('effective_from', '<=', $on->toDateString())
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $on->toDateString()))->orderByDesc('effective_from')->first();

        return $row === null ? $fallback : (int) $row->price_minor;
    }

    private function discountFor(int $customerId, int $connectionId, int $amount, CarbonImmutable $on): int
    {
        $rows = DB::connection('tenant')->table('discounts')->where('customer_id', $customerId)->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('connection_id')->orWhere('connection_id', $connectionId))
            ->where('valid_from', '<=', $on->toDateString())->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $on->toDateString()))->get();
        $best = 0;
        $sum = 0;
        foreach ($rows as $d) {
            $v = $d->type === 'percent' ? Pricing::scaled($amount, (int) $d->value, 10000, 'nearest_1') : (int) $d->value;
            $best = max($best, $v);
            $sum += $v;
        }

        return min($amount, $this->settings->bool('billing.discount.stackable') ? $sum : $best);
    }
}
