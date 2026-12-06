<?php

declare(strict_types=1);

namespace App\Domain\Reseller;

use App\Domain\Billing\BusinessClock;
use App\Domain\Billing\Recharges;
use App\Domain\Events\Dto\EventData;
use App\Domain\Events\EventPublisher;
use App\Domain\Ledger\Dto\JournalData;
use App\Domain\Ledger\Dto\JournalLineData as L;
use App\Domain\Ledger\LedgerService;
use App\Domain\Ledger\Money;
use App\Domain\Payments\PaymentService;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The reseller wallet (RESELLER_WALLET in the ledger): top-ups credit it, a recharge spends the wholesale price from it.
 * A positive balance is money the reseller has paid in ahead; a negative one is what they owe, up to their credit limit.
 */
final class ResellerWallet
{
    public function __construct(
        private readonly LedgerService $ledger,
        private readonly Recharges $recharges,
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly EventPublisher $events,
        private readonly BusinessClock $clock,
    ) {}

    public function balance(int $resellerId): int
    {
        return (int) DB::connection('tenant')->table('party_balances')->join('ledger_accounts', 'ledger_accounts.id', '=', 'party_balances.account_id')
            ->where('ledger_accounts.code', 'RESELLER_WALLET')->where('party_balances.party_type', 'reseller')->where('party_balances.party_id', $resellerId)->value('party_balances.balance_minor');
    }

    /** Staff record that a reseller paid in. Nothing reaches the wallet until a second person approves. */
    public function requestTopup(int $actorId, int $resellerId, int $amountMinor, string $method, ?string $trxId, int $moneyAccountId, ?string $note): int
    {
        $this->authorizer->ensure($actorId, 'resellers.manage');

        return $this->insertTopup($actorId, 'staff', $resellerId, $amountMinor, $method, $trxId, $moneyAccountId, $note);
    }

    /**
     * The reseller says they paid in. No staff permission is checked here: the caller (the reseller portal) has already proved who the user is.
     * The ISP account the money landed in is chosen by staff when they approve.
     */
    public function requestTopupFor(int $userId, int $resellerId, int $amountMinor, string $method, ?string $trxId, ?string $note): int
    {
        return $this->insertTopup($userId, 'reseller', $resellerId, $amountMinor, $method, $trxId, null, $note);
    }

    private function insertTopup(int $actorId, string $source, int $resellerId, int $amountMinor, string $method, ?string $trxId, ?int $moneyAccountId, ?string $note): int
    {
        if ($amountMinor <= 0 || $amountMinor > 100_000_000_00) {
            throw new PermissionException('The amount must be more than zero.');
        }
        if (! in_array($method, PaymentService::METHODS, true)) {
            throw new PermissionException('Unknown payment method.');
        }
        $db = DB::connection('tenant');
        $reseller = $db->table('resellers')->where('id', $resellerId)->first() ?? throw new PermissionException('Unknown reseller.');
        if ($source === 'reseller' && $reseller->status !== 'active') {
            throw new PermissionException('This reseller is suspended.');
        }
        if ($moneyAccountId !== null) {
            $db->table('money_accounts')->where('id', $moneyAccountId)->where('is_active', true)->first() ?? throw new PermissionException('Unknown money account.');
        }
        $key = $trxId === null || $trxId === '' ? null : "{$method}:{$trxId}";
        if ($key !== null && $db->table('reseller_topups')->where('trx_key', $key)->where('status', '!=', 'rejected')->exists()) {
            throw new PermissionException("Transaction {$trxId} was already recorded.");
        }
        $id = (int) $db->table('reseller_topups')->insertGetId(['reseller_id' => $resellerId, 'amount_minor' => $amountMinor, 'method' => $method, 'trx_id' => $trxId,
            'trx_key' => $key, 'money_account_id' => $moneyAccountId, 'status' => 'pending', 'source' => $source, 'requested_by' => $actorId, 'note' => $note === null ? null : mb_substr($note, 0, 255), 'created_at' => $this->clock->nowUtc()]);
        $this->audit->record($actorId, 'reseller.topup_requested', 'allowed', 'reseller', $resellerId, meta: ['topup_id' => $id, 'amount_minor' => $amountMinor]);

        return $id;
    }

    public function approveTopup(int $actorId, int $topupId, ?int $moneyAccountId = null): void
    {
        $db = DB::connection('tenant');
        $t = $db->table('reseller_topups')->where('id', $topupId)->first() ?? throw new PermissionException('Unknown top-up.');
        $this->authorizer->ensure($actorId, 'resellers.wallet.topup_approve', amount: (int) $t->amount_minor);
        $db->transaction(function () use ($actorId, $topupId, $moneyAccountId): void {
            $db = DB::connection('tenant');
            $t = $db->table('reseller_topups')->where('id', $topupId)->lockForUpdate()->first() ?? throw new PermissionException('Unknown top-up.');
            if ($t->status !== 'pending') {
                throw new PermissionException('This top-up has already been decided.');
            }
            if ((int) $t->requested_by === $actorId) {
                throw new PermissionException('A top-up needs a second person to approve it.'); // maker-checker
            }
            $accountId = (int) ($t->money_account_id ?? $moneyAccountId ?? 0);
            $account = $db->table('money_accounts')->where('id', $accountId)->where('is_active', true)->first() ?? throw new PermissionException('Say which account the money was received in.');
            $journal = $this->ledger->post(new JournalData('reseller_topup', $this->clock->today(), "reseller-topup:{$topupId}", [
                L::debit(PaymentService::LEDGER[$account->kind] ?? 'CASH_ON_HAND', Money::ofMinor((int) $t->amount_minor), 'money_account', $accountId),
                L::credit('RESELLER_WALLET', Money::ofMinor((int) $t->amount_minor), 'reseller', (int) $t->reseller_id),
            ], 'reseller_topup', $topupId, null, $actorId));
            $db->table('reseller_topups')->where('id', $topupId)->update(['status' => 'approved', 'money_account_id' => $accountId, 'decided_by' => $actorId, 'decided_at' => $this->clock->nowUtc(), 'journal_id' => $journal->id]);
            $this->audit->record($actorId, 'reseller.topup_approved', 'allowed', 'reseller', (int) $t->reseller_id, meta: ['topup_id' => $topupId, 'amount_minor' => (int) $t->amount_minor]);
        });
    }

    public function rejectTopup(int $actorId, int $topupId): void
    {
        $this->authorizer->ensure($actorId, 'resellers.wallet.topup_approve');
        $n = DB::connection('tenant')->table('reseller_topups')->where('id', $topupId)->where('status', 'pending')
            ->update(['status' => 'rejected', 'decided_by' => $actorId, 'decided_at' => $this->clock->nowUtc(), 'trx_key' => null]);
        if ($n === 0) {
            throw new PermissionException('This top-up has already been decided.');
        }
        $this->audit->record($actorId, 'reseller.topup_rejected', 'allowed', 'reseller_topup', $topupId);
    }

    /**
     * The reseller's [Recharge] button: the customer's validity moves one month and the wholesale price leaves the reseller wallet.
     * The customer pays the reseller (their own business); the ISP only sees the wholesale sale.
     *
     * @return int the recharge id
     */
    public function recharge(int $actorId, int $resellerId, int $connectionId): int
    {
        $this->authorizer->ensure($actorId, 'recharge.apply');

        return $this->rechargeFor($actorId, $resellerId, $connectionId);
    }

    /**
     * Same recharge, without the staff permission check: the reseller portal calls this after it has proved the user belongs to $resellerId.
     * Everything that protects the money (ownership of the customer, rate, credit limit, active reseller) is checked here either way.
     */
    public function rechargeFor(int $actorId, int $resellerId, int $connectionId): int
    {
        $id = DB::connection('tenant')->transaction(function () use ($actorId, $resellerId, $connectionId): int {
            $db = DB::connection('tenant');
            $conn = $db->table('connections')->where('id', $connectionId)->first() ?? throw new PermissionException('Unknown connection.');
            $db->table('customers')->where('id', $conn->customer_id)->lockForUpdate()->first(); // customer, then reseller: the lock order everywhere
            $reseller = $db->table('resellers')->where('id', $resellerId)->lockForUpdate()->first() ?? throw new PermissionException('Unknown reseller.');
            $customer = $db->table('customers')->where('id', $conn->customer_id)->first();
            if ($reseller->status !== 'active') {
                throw new PermissionException('This reseller is suspended.');
            }
            if ($customer === null || (int) $customer->reseller_id !== $resellerId) {
                throw new PermissionException('This customer does not belong to the reseller.');
            }
            $wholesale = (int) $db->table('reseller_package_rates')->where('reseller_id', $resellerId)->where('package_id', $conn->package_id)->value('wholesale_price_minor');
            if ($wholesale <= 0) {
                throw new PermissionException('This reseller has no wholesale rate for the package.');
            }
            $after = $this->balance($resellerId) - $wholesale;
            if ($after < -(int) $reseller->credit_limit_minor) {
                throw new PermissionException('The reseller wallet is short: the balance after this recharge would be below the credit limit.');
            }
            $rid = $this->recharges->apply($connectionId, null, 'reseller', $actorId, $resellerId, $wholesale);
            if ($rid === null) {
                throw new PermissionException('This connection is already paid far enough ahead.');
            }
            $this->audit->record($actorId, 'reseller.recharge', 'allowed', 'connection', $connectionId, meta: ['recharge_id' => $rid, 'reseller_id' => $resellerId, 'wholesale_minor' => $wholesale]);
            if ((int) $reseller->low_balance_minor > 0 && $after < (int) $reseller->low_balance_minor) {
                $this->events->publish(new EventData('ResellerFundsLow', 'reseller', $resellerId, ['reseller_id' => $resellerId, 'balance_minor' => $after]));
            }

            return $rid;
        });

        return $id;
    }

    /** A recharge keyed in by mistake: the wholesale price goes back to the wallet and the expiry rolls back. */
    public function voidRecharge(int $actorId, int $rechargeId, string $reason): void
    {
        $this->authorizer->ensure($actorId, 'payments.reverse');
        DB::connection('tenant')->transaction(function () use ($actorId, $rechargeId, $reason): void {
            $r = DB::connection('tenant')->table('recharges')->where('id', $rechargeId)->whereNotNull('reseller_id')->first() ?? throw new PermissionException('Unknown reseller recharge.');
            DB::connection('tenant')->table('customers')->where('id', $r->customer_id)->lockForUpdate()->first();
            DB::connection('tenant')->table('resellers')->where('id', $r->reseller_id)->lockForUpdate()->first();
            $this->recharges->reverse($rechargeId, $actorId, $reason);
            $this->audit->record($actorId, 'reseller.recharge_voided', 'allowed', 'reseller', (int) $r->reseller_id, meta: ['recharge_id' => $rechargeId, 'reason' => $reason]);
        });
    }

    /** @return list<array<string, mixed>> */
    public function topups(int $resellerId): array
    {
        return array_values(DB::connection('tenant')->table('reseller_topups')->where('reseller_id', $resellerId)->orderByDesc('id')->limit(30)
            ->get(['id', 'amount_minor', 'method', 'trx_id', 'status', 'source', 'money_account_id', 'requested_by', 'decided_by', 'note', 'created_at'])->map(fn (stdClass $t): array => (array) $t)->all());
    }

    /**
     * Wallet lines, newest first, each with the balance after it (so the page reads like a passbook).
     *
     * @return list<array<string, mixed>>
     */
    public function statement(int $resellerId, int $limit = 50): array
    {
        $rows = DB::connection('tenant')->table('journal_lines')->join('journals', 'journals.id', '=', 'journal_lines.journal_id')->join('ledger_accounts', 'ledger_accounts.id', '=', 'journal_lines.account_id')
            ->where('ledger_accounts.code', 'RESELLER_WALLET')->where('journal_lines.party_type', 'reseller')->where('journal_lines.party_id', $resellerId)
            ->orderByDesc('journals.id')->orderByDesc('journal_lines.id')->limit($limit)
            ->get(['journals.id as journal_id', 'journals.type', 'journals.memo', 'journals.posted_at', 'journals.ref_type', 'journals.ref_id', 'journal_lines.debit_minor', 'journal_lines.credit_minor']);
        $balance = $this->balance($resellerId);
        $out = [];
        foreach ($rows as $r) {
            $delta = (int) $r->credit_minor - (int) $r->debit_minor; // a credit adds to what the ISP holds for the reseller
            $out[] = ['journal_id' => (int) $r->journal_id, 'type' => $r->ref_type === 'recharge' ? 'recharge' : (string) $r->type, 'memo' => $r->memo, 'at' => (string) $r->posted_at, 'delta_minor' => $delta, 'balance_minor' => $balance];
            $balance -= $delta;
        }

        return $out;
    }
}
