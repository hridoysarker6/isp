<?php

declare(strict_types=1);

namespace App\Domain\Payments;

use App\Domain\Billing\BusinessClock;
use App\Domain\Billing\InvoiceService;
use App\Domain\Billing\Recharges;
use App\Domain\Billing\Wallets;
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
 * Money in: record, allocate, post, recharge — one DB transaction (docs/10 §৭).
 * Nothing here is "eventually": a consumer failing later can never leave money half-applied.
 */
final class PaymentService
{
    public const METHODS = ['cash', 'bkash', 'nagad', 'rocket', 'bank', 'card'];

    public const CHANNELS = ['counter', 'collector', 'portal', 'gateway', 'sms_match', 'reseller', 'manual'];

    /** Channels where a person is standing there, so a bad amount can simply be refused (docs/10 §৭). */
    private const SYNC = ['counter', 'collector', 'reseller', 'manual'];

    public const LEDGER = ['cash_drawer' => 'CASH_ON_HAND', 'collector' => 'CASH_ON_HAND', 'bkash' => 'BKASH_CLEARING', 'nagad' => 'NAGAD_CLEARING', 'rocket' => 'BANK', 'bank' => 'BANK'];

    public function __construct(
        private readonly LedgerService $ledger,
        private readonly InvoiceService $invoices,
        private readonly Recharges $recharges,
        private readonly Wallets $wallets,
        private readonly NumberSequences $numbers,
        private readonly SettingsResolver $settings,
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly EventPublisher $events,
        private readonly BusinessClock $clock,
    ) {}

    /**
     * @param  list<array{kind: string, amount_minor: int, certificate_no?: ?string}>  $deductions  AIT/VDS withheld by a corporate customer
     * @param  list<int>|null  $specifiedInvoices  invoice ids to pay, in order (allocation order "specified")
     * @return array{payment_id: int, receipt_no: string, allocated_minor: int, wallet_minor: int, recharges: int, duplicate: bool}
     */
    public function receive(?int $actorId, int $customerId, int $amountMinor, string $method, string $channel, int $moneyAccountId, string $idempotencyKey,
        ?string $trxId = null, ?int $targetConnectionId = null, array $deductions = [], ?array $specifiedInvoices = null, ?string $senderMsisdn = null,
        ?CarbonImmutable $receivedAt = null, ?string $notes = null): array
    {
        if (! in_array($method, self::METHODS, true) || ! in_array($channel, self::CHANNELS, true)) {
            throw new PermissionException('Unknown payment method or channel.');
        }
        if ($amountMinor <= 0) {
            throw new PermissionException('The amount must be more than zero.');
        }
        $today = $this->clock->today();
        if ($actorId !== null) {
            $this->authorizer->ensure($actorId, $method === 'cash' ? 'payments.receive.cash' : 'payments.receive.digital_manual', amount: $amountMinor);
            if ($deductions !== []) {
                $this->authorizer->ensure($actorId, 'payments.tax_deduction.record');
            }
            if ($receivedAt !== null && $this->clock->dateOf($receivedAt->utc()->format('Y-m-d H:i:s'))->lessThan($today)) {
                $this->authorizer->ensure($actorId, 'payments.backdate', amount: (int) $this->clock->dateOf($receivedAt->utc()->format('Y-m-d H:i:s'))->diffInDays($today));
            }
        }
        if ($deductions !== [] && ! $this->settings->bool('tax.withholding.enabled')) {
            throw new PermissionException('Tax deduction at source is not switched on for this ISP.');
        }

        return DB::connection('tenant')->transaction(function () use ($actorId, $customerId, $amountMinor, $method, $channel, $moneyAccountId, $idempotencyKey, $trxId,
            $targetConnectionId, $deductions, $specifiedInvoices, $senderMsisdn, $receivedAt, $notes): array {
            $db = DB::connection('tenant');
            $existing = $db->table('payments')->where('idempotency_key', $idempotencyKey)->first()
                ?? ($trxId === null ? null : $db->table('payments')->where('trx_key', "{$method}:{$trxId}")->first());
            if ($existing !== null) {
                if ((int) $existing->customer_id !== $customerId) {
                    throw new PermissionException("Transaction {$trxId} was already recorded for another customer.");
                }

                return $this->summary($existing, true);
            }
            $customer = $db->table('customers')->where('id', $customerId)->lockForUpdate()->first() ?? throw new PermissionException('Unknown customer.');
            $account = $db->table('money_accounts')->where('id', $moneyAccountId)->where('is_active', true)->first() ?? throw new PermissionException('Unknown money account.');
            $session = null;
            if ($method === 'cash' && $channel === 'counter' && $actorId !== null) {
                $session = $db->table('teller_sessions')->where('user_id', $actorId)->where('money_account_id', $moneyAccountId)->where('status', 'open')->first()
                    ?? throw new PermissionException('Open a teller session before taking counter cash.');
            }

            $deducted = 0;
            foreach ($deductions as $d) {
                if (! in_array($d['kind'], ['ait', 'vds'], true) || $d['amount_minor'] <= 0) {
                    throw new PermissionException('A deduction must be AIT or VDS with an amount above zero.');
                }
                $deducted += $d['amount_minor'];
            }
            $settle = $amountMinor + $deducted;

            [$allocations, $left] = $this->allocate((int) $customer->id, $settle, $targetConnectionId, $specifiedInvoices, in_array($channel, self::SYNC, true));
            $allocated = $settle - $left;
            if ($left > $amountMinor) {
                throw new PermissionException('The tax deducted is more than the invoices being paid.');
            }
            if ($left > 0 && in_array($channel, self::SYNC, true) && $this->settings->get('payment.overpay.handling') === 'reject') {
                throw new PermissionException('This payment is more than the customer owes and overpayment is not accepted here.');
            }

            $now = $this->clock->nowUtc();
            $received = $receivedAt === null ? $now : $receivedAt->utc()->format('Y-m-d H:i:s');
            $businessDate = $this->clock->dateOf($received);
            $paymentId = (int) $db->table('payments')->insertGetId([
                'uuid' => (string) Str::uuid(), 'receipt_no' => $this->numbers->next('receipt'), 'customer_id' => $customerId, 'amount_minor' => $amountMinor, 'method' => $method,
                'channel' => $channel, 'money_account_id' => $moneyAccountId, 'target_connection_id' => $targetConnectionId, 'trx_id' => $trxId, 'sender_msisdn' => $senderMsisdn,
                'status' => 'completed', 'received_by' => $actorId, 'teller_session_id' => $session?->id, 'idempotency_key' => $idempotencyKey,
                'trx_key' => $trxId === null ? null : "{$method}:{$trxId}", 'received_at' => $received, 'business_date' => $businessDate->toDateString(),
                'deduction_minor' => $deducted, 'wallet_minor' => $left, 'notes' => $notes === null ? null : mb_substr($notes, 0, 255), 'created_at' => $now, 'updated_at' => $now,
            ]);

            $ledgerCode = self::LEDGER[$account->kind] ?? 'CASH_ON_HAND';
            $lines = [L::debit($ledgerCode, Money::ofMinor($amountMinor), 'money_account', $moneyAccountId)];
            foreach ($deductions as $d) {
                $lines[] = L::debit($d['kind'] === 'ait' ? 'AIT_RECEIVABLE' : 'VDS_RECEIVABLE', Money::ofMinor($d['amount_minor']));
                $db->table('payment_tax_deductions')->insert(['payment_id' => $paymentId, 'kind' => $d['kind'], 'amount_minor' => $d['amount_minor'], 'certificate_no' => $d['certificate_no'] ?? null]);
            }
            if ($allocated > 0) {
                $lines[] = L::credit('AR_CUSTOMER', Money::ofMinor($allocated), 'customer', $customerId);
            }
            if ($left > 0) {
                $lines[] = L::credit('CUSTOMER_WALLET', Money::ofMinor($left), 'customer', $customerId);
            }
            $journalId = $this->ledger->post(new JournalData('payment', $businessDate, "payment:{$paymentId}", $lines, 'payment', $paymentId, null, $actorId))->id;
            $db->table('payments')->where('id', $paymentId)->update(['journal_id' => $journalId]);

            foreach ($allocations as $invoiceId => $amount) {
                $db->table('payment_allocations')->insert(['payment_id' => $paymentId, 'invoice_id' => $invoiceId, 'target' => 'invoice', 'amount_minor' => $amount]);
                $db->table('invoices')->where('id', $invoiceId)->increment('paid_minor', $amount);
                $this->invoices->settle($invoiceId);
            }
            if ($left > 0) {
                $db->table('payment_allocations')->insert(['payment_id' => $paymentId, 'invoice_id' => null, 'target' => 'wallet', 'amount_minor' => $left]);
            }
            $made = $left > 0 ? $this->recharges->autoApply($customerId, $targetConnectionId, $paymentId) : 0;

            $this->events->publish(new EventData('PaymentCompleted', 'payment', $paymentId, ['payment_id' => $paymentId, 'customer_id' => $customerId, 'amount_minor' => $amountMinor, 'wallet_minor' => $left],
                $actorId === null ? 'system' : 'user', $actorId === null ? null : (string) $actorId));
            $this->audit->record($actorId, 'payment.received', 'allowed', 'payment', $paymentId, meta: ['amount_minor' => $amountMinor, 'method' => $method, 'channel' => $channel]);
            $row = $db->table('payments')->where('id', $paymentId)->first() ?? throw new PermissionException('Payment vanished.');

            return $this->summary($row, false);
        });
    }

    /** A wrongly taken payment is undone as a whole: every line mirrored, invoices reopened (docs/10 §৭). */
    public function reverse(int $actorId, int $paymentId, string $reason): void
    {
        $this->authorizer->ensure($actorId, 'payments.reverse');
        DB::connection('tenant')->transaction(function () use ($actorId, $paymentId, $reason): void {
            $db = DB::connection('tenant');
            $p = $db->table('payments')->where('id', $paymentId)->lockForUpdate()->first() ?? throw new PermissionException('Unknown payment.');
            if ($p->status !== 'completed') {
                throw new PermissionException('Only a completed payment can be reversed.');
            }
            $db->table('customers')->where('id', $p->customer_id)->lockForUpdate()->first();
            if ((int) $p->refunded_minor > 0) {
                throw new PermissionException('This payment was partly refunded; the refund has to be undone first.');
            }
            foreach ($db->table('recharges')->where('payment_id', $paymentId)->whereNull('reversed_at')->get() as $r) {
                $this->recharges->reverse((int) $r->id, $actorId, "Payment {$p->receipt_no} reversed");
            }
            if ($this->wallets->balance((int) $p->customer_id) < (int) $p->wallet_minor) {
                throw new PermissionException('The wallet money from this payment has already been spent; reverse that first.');
            }
            foreach ($db->table('payment_allocations')->where('payment_id', $paymentId)->where('target', 'invoice')->whereNull('reversed_at')->get() as $a) {
                $db->table('invoices')->where('id', $a->invoice_id)->decrement('paid_minor', (int) $a->amount_minor);
                $db->table('payment_allocations')->where('id', $a->id)->update(['reversed_at' => $this->clock->nowUtc()]);
                $this->invoices->settle((int) $a->invoice_id);
            }
            $db->table('payment_allocations')->where('payment_id', $paymentId)->where('target', 'wallet')->update(['reversed_at' => $this->clock->nowUtc()]);
            $db->table('payment_tax_deductions')->where('payment_id', $paymentId)->update(['status' => 'rejected']);
            $this->ledger->reverseById((int) $p->journal_id, "payment-reverse:{$paymentId}", $reason, $actorId);
            $db->table('payments')->where('id', $paymentId)->update(['status' => 'reversed', 'trx_key' => null, 'reversed_by' => $actorId, 'reverse_reason' => mb_substr($reason, 0, 255), 'updated_at' => $this->clock->nowUtc()]);
            $this->events->publish(new EventData('PaymentReversed', 'payment', $paymentId, ['payment_id' => $paymentId], 'user', (string) $actorId));
            $this->audit->record($actorId, 'payment.reversed', 'allowed', 'payment', $paymentId, meta: ['reason' => $reason]);
        });
    }

    /**
     * Whether this refund could be made at all, whoever makes it. Used before a refund is sent for approval and again
     * when it is carried out.
     *
     * @return array{0: stdClass, 1: stdClass} the payment and the money account
     */
    public function assertRefundable(int $paymentId, int $amountMinor, int $moneyAccountId): array
    {
        $db = DB::connection('tenant');
        $p = $db->table('payments')->where('id', $paymentId)->first() ?? throw new PermissionException('Unknown payment.');
        if ($p->status !== 'completed' || $amountMinor <= 0 || $amountMinor > (int) $p->amount_minor - (int) $p->refunded_minor) {
            throw new PermissionException('A refund must be more than zero and no more than what was paid and not yet refunded.');
        }
        if ($amountMinor > $this->wallets->balance((int) $p->customer_id)) {
            throw new PermissionException('Only wallet money can be refunded; the customer\'s wallet does not hold that much.');
        }
        $account = $db->table('money_accounts')->where('id', $moneyAccountId)->where('is_active', true)->first() ?? throw new PermissionException('Unknown money account.');

        return [$p, $account];
    }

    /** Hands wallet money back to the customer. Never more than they paid in, never more than the wallet holds. */
    public function refund(int $actorId, int $paymentId, int $amountMinor, string $reason, int $moneyAccountId): int
    {
        $this->authorizer->ensure($actorId, 'payments.refund', amount: $amountMinor);

        return DB::connection('tenant')->transaction(function () use ($actorId, $paymentId, $amountMinor, $reason, $moneyAccountId): int {
            $db = DB::connection('tenant');
            $p = $db->table('payments')->where('id', $paymentId)->lockForUpdate()->first() ?? throw new PermissionException('Unknown payment.');
            $db->table('customers')->where('id', $p->customer_id)->lockForUpdate()->first();
            [$p, $account] = $this->assertRefundable($paymentId, $amountMinor, $moneyAccountId);
            $refundId = (int) $db->table('refunds')->insertGetId(['payment_id' => $paymentId, 'customer_id' => $p->customer_id, 'amount_minor' => $amountMinor, 'money_account_id' => $moneyAccountId,
                'reason' => mb_substr($reason, 0, 255), 'approved_by' => $actorId, 'created_at' => $this->clock->nowUtc()]);
            $jid = $this->ledger->post(new JournalData('refund', $this->clock->today(), "refund:{$refundId}", [
                L::debit('CUSTOMER_WALLET', Money::ofMinor($amountMinor), 'customer', (int) $p->customer_id),
                L::credit(self::LEDGER[$account->kind] ?? 'CASH_ON_HAND', Money::ofMinor($amountMinor), 'money_account', $moneyAccountId),
            ], 'refund', $refundId, $reason, $actorId))->id;
            $db->table('refunds')->where('id', $refundId)->update(['journal_id' => $jid]);
            $db->table('payments')->where('id', $paymentId)->increment('refunded_minor', $amountMinor);
            $this->events->publish(new EventData('RefundIssued', 'payment', $paymentId, ['payment_id' => $paymentId, 'amount_minor' => $amountMinor], 'user', (string) $actorId));
            $this->audit->record($actorId, 'payment.refunded', 'allowed', 'payment', $paymentId, meta: ['amount_minor' => $amountMinor, 'reason' => $reason]);

            return $refundId;
        });
    }

    /** Money received for an invoice that was already written off (docs/10 §৭): income, not a receivable. */
    public function recoverWrittenOff(int $actorId, int $invoiceId, int $amountMinor, int $moneyAccountId, string $idempotencyKey): void
    {
        $this->authorizer->ensure($actorId, 'payments.receive.cash', amount: $amountMinor);
        DB::connection('tenant')->transaction(function () use ($invoiceId, $amountMinor, $moneyAccountId, $actorId, $idempotencyKey): void {
            $db = DB::connection('tenant');
            $inv = $db->table('invoices')->where('id', $invoiceId)->lockForUpdate()->first() ?? throw new PermissionException('Unknown invoice.');
            $account = $db->table('money_accounts')->where('id', $moneyAccountId)->where('is_active', true)->first() ?? throw new PermissionException('Unknown money account.');
            if ($inv->status !== 'written_off' || $amountMinor <= 0 || $amountMinor > (int) $inv->written_off_minor) {
                throw new PermissionException('Only a written-off invoice can have money recovered, and not more than was written off.');
            }
            $this->ledger->post(new JournalData('payment', $this->clock->today(), "recover:{$idempotencyKey}", [
                L::debit(self::LEDGER[$account->kind] ?? 'CASH_ON_HAND', Money::ofMinor($amountMinor), 'money_account', $moneyAccountId),
                L::credit('BAD_DEBT_RECOVERED', Money::ofMinor($amountMinor)),
            ], 'invoice', $invoiceId, 'Recovered after write-off', $actorId));
            $this->audit->record($actorId, 'invoice.recovered', 'allowed', 'invoice', $invoiceId, meta: ['amount_minor' => $amountMinor]);
        });
    }

    /**
     * Splits money across the customer's open invoices. Target connection first, then connections already limited, then the chosen order.
     *
     * @param  list<int>|null  $specified
     * @return array{0: array<int, int>, 1: int} [invoice id => amount, left over]
     */
    private function allocate(int $customerId, int $amount, ?int $targetConnectionId, ?array $specified, bool $sync): array
    {
        $db = DB::connection('tenant');
        $order = (string) $this->settings->get('payment.allocation.order');
        $open = $db->table('invoices')->where('customer_id', $customerId)->whereIn('status', ['issued', 'partial'])->lockForUpdate()->get();
        $limited = $db->table('connections')->where('customer_id', $customerId)->where('service_level', '!=', 'full')->pluck('id')->map(fn ($v): int => (int) $v)->all();
        $rank = function (stdClass $i) use ($targetConnectionId, $limited): int {
            if ($targetConnectionId !== null && (int) $i->connection_id === $targetConnectionId) {
                return 0;
            }

            return $i->connection_id !== null && in_array((int) $i->connection_id, $limited, true) ? 1 : 2;
        };
        if ($specified !== null || $order === 'specified') {
            $ids = $specified ?? [];
            $invoices = $open->filter(fn (stdClass $i): bool => in_array((int) $i->id, $ids, true))->sortBy(fn (stdClass $i): int => (int) array_search((int) $i->id, $ids, true));
        } else {
            $invoices = $open->sort(function (stdClass $a, stdClass $b) use ($rank, $order): int {
                $r = $rank($a) <=> $rank($b);
                if ($r !== 0) {
                    return $r;
                }
                $d = $order === 'newest_first' ? strcmp((string) $b->due_date, (string) $a->due_date) : strcmp((string) $a->due_date, (string) $b->due_date);

                return $d !== 0 ? $d : ((int) $a->id <=> (int) $b->id);
            });
        }

        $out = [];
        $left = $amount;
        $policy = (string) $this->settings->get('payment.partial.policy');
        foreach ($invoices as $inv) {
            if ($left <= 0) {
                break;
            }
            $owed = $this->invoices->outstanding($inv);
            $take = min($left, $owed);
            if ($take <= 0) {
                continue;
            }
            if ($take < $owed && $sync) {
                if ($policy === 'reject') {
                    throw new PermissionException("Partial payment is not accepted; {$inv->invoice_no} needs the full amount.");
                }
                if ($policy === 'min_percent' && $take * 100 < $owed * $this->settings->int('payment.partial.min_percent')) {
                    throw new PermissionException("At least {$this->settings->int('payment.partial.min_percent')}% of {$inv->invoice_no} must be paid.");
                }
            }
            $out[(int) $inv->id] = $take;
            $left -= $take;
        }

        return [$out, $left];
    }

    /** @return array{payment_id: int, receipt_no: string, allocated_minor: int, wallet_minor: int, recharges: int, duplicate: bool} */
    private function summary(stdClass $p, bool $duplicate): array
    {
        $recharges = DB::connection('tenant')->table('recharges')->where('payment_id', $p->id)->whereNull('reversed_at')->count();

        return ['payment_id' => (int) $p->id, 'receipt_no' => (string) $p->receipt_no, 'allocated_minor' => (int) $p->amount_minor + (int) $p->deduction_minor - (int) $p->wallet_minor,
            'wallet_minor' => (int) $p->wallet_minor, 'recharges' => $recharges, 'duplicate' => $duplicate];
    }
}
