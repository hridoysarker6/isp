<?php

declare(strict_types=1);

namespace App\Domain\Collector;

use App\Domain\Billing\BusinessClock;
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

/** The ISP's side of field collection: who collects, from whom, how much cash they may hold, and taking their cash in (docs/13 §১২). */
final class Collectors
{
    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly LedgerService $ledger,
        private readonly BusinessClock $clock,
    ) {}

    /** Cash the collector is holding right now: what the ledger says is in their cash account. */
    public function cashOnHand(int $moneyAccountId): int
    {
        return (int) DB::connection('tenant')->table('party_balances')->join('ledger_accounts', 'ledger_accounts.id', '=', 'party_balances.account_id')
            ->where('ledger_accounts.code', 'CASH_ON_HAND')->where('party_balances.party_type', 'money_account')->where('party_balances.party_id', $moneyAccountId)->value('party_balances.balance_minor');
    }

    /** @return list<array<string, mixed>> */
    public function list(int $actorId): array
    {
        $this->authorizer->ensure($actorId, 'collectors.manage', readOnly: true);
        $db = DB::connection('tenant');
        $counts = $db->table('collector_assignments')->selectRaw('collector_user_id, count(*) as n')->groupBy('collector_user_id')->pluck('n', 'collector_user_id');

        return array_values($db->table('collectors')->join('users', 'users.id', '=', 'collectors.user_id')->orderBy('users.name')
            ->get(['collectors.user_id', 'collectors.money_account_id', 'collectors.cash_limit_minor', 'collectors.status', 'users.name', 'users.email', 'users.phone'])
            ->map(fn (stdClass $c): array => [
                'user_id' => (int) $c->user_id, 'name' => (string) $c->name, 'contact' => (string) ($c->phone ?: $c->email), 'status' => (string) $c->status,
                'cash_limit_minor' => (int) $c->cash_limit_minor, 'cash_minor' => $this->cashOnHand((int) $c->money_account_id), 'customers' => (int) ($counts[$c->user_id] ?? 0),
            ])->all());
    }

    /** Makes an existing login (with the collector role) a collector and opens the cash account their cash will be counted in. */
    public function enrol(int $actorId, int $userId, int $cashLimitMinor): void
    {
        $this->authorizer->ensure($actorId, 'collectors.manage');
        $db = DB::connection('tenant');
        $user = $db->table('users')->where('id', $userId)->first() ?? throw new PermissionException('Unknown user.');
        if (! $db->table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('user_roles.user_id', $userId)->where('roles.code', 'collector')->exists()) {
            throw new PermissionException('This person does not have the Collector role.');
        }
        if ($db->table('collectors')->where('user_id', $userId)->exists()) {
            throw new PermissionException('Already a collector.');
        }
        if ($cashLimitMinor < 0) {
            throw new PermissionException('The cash limit cannot be negative.');
        }
        $now = $this->clock->nowUtc();
        $db->transaction(function () use ($db, $userId, $user, $cashLimitMinor, $now): void {
            $accountId = (int) $db->table('money_accounts')->insertGetId([
                'code' => 'COL-'.$userId, 'name' => 'Collector '.$user->name, 'kind' => 'collector', 'owner_user_id' => $userId, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $db->table('collectors')->insert(['user_id' => $userId, 'money_account_id' => $accountId, 'cash_limit_minor' => $cashLimitMinor, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        });
        $this->audit->record($actorId, 'collector.enrolled', 'allowed', 'user', $userId, meta: ['cash_limit_minor' => $cashLimitMinor]);
    }

    public function update(int $actorId, int $userId, int $cashLimitMinor, string $status): void
    {
        $this->authorizer->ensure($actorId, 'collectors.manage');
        if ($cashLimitMinor < 0 || ! in_array($status, ['active', 'suspended'], true)) {
            throw new PermissionException('Give a cash limit of zero or more, and a status of active or suspended.');
        }
        $n = DB::connection('tenant')->table('collectors')->where('user_id', $userId)->update(['cash_limit_minor' => $cashLimitMinor, 'status' => $status, 'updated_at' => $this->clock->nowUtc()]);
        if ($n === 0) {
            throw new PermissionException('Unknown collector.');
        }
        $this->audit->record($actorId, 'collector.updated', 'allowed', 'user', $userId, meta: ['cash_limit_minor' => $cashLimitMinor, 'status' => $status]);
    }

    /**
     * Gives a collector these customers (by code). A customer already with another collector is not moved silently.
     *
     * @param  list<string>  $codes
     * @return array{assigned: int, skipped: list<string>}
     */
    public function assign(int $actorId, int $userId, array $codes, ?string $route): array
    {
        $this->authorizer->ensure($actorId, 'collectors.manage');
        $db = DB::connection('tenant');
        $db->table('collectors')->where('user_id', $userId)->first() ?? throw new PermissionException('Unknown collector.');
        $assigned = 0;
        $skipped = [];
        foreach (array_unique(array_filter(array_map('trim', $codes))) as $code) {
            $c = $db->table('customers')->where('code', $code)->first();
            $mine = $c === null ? null : $db->table('collector_assignments')->where('customer_id', $c->id)->first();
            if ($c === null || ($mine !== null && (int) $mine->collector_user_id !== $userId)) {
                $skipped[] = $code;

                continue;
            }
            $db->table('collector_assignments')->updateOrInsert(['customer_id' => $c->id], ['collector_user_id' => $userId, 'route' => $route === null || $route === '' ? null : mb_substr($route, 0, 60), 'created_at' => $this->clock->nowUtc()]);
            $assigned++;
        }
        $this->audit->record($actorId, 'collector.customers_assigned', 'allowed', 'user', $userId, meta: ['assigned' => $assigned, 'skipped' => count($skipped)]);

        return ['assigned' => $assigned, 'skipped' => $skipped];
    }

    public function release(int $actorId, int $userId, int $customerId): void
    {
        $this->authorizer->ensure($actorId, 'collectors.manage');
        DB::connection('tenant')->table('collector_assignments')->where('collector_user_id', $userId)->where('customer_id', $customerId)->delete();
        $this->audit->record($actorId, 'collector.customer_released', 'allowed', 'user', $userId, meta: ['customer_id' => $customerId]);
    }

    /** @return array<string, mixed> */
    public function show(int $actorId, int $userId): array
    {
        $this->authorizer->ensure($actorId, 'collectors.manage', readOnly: true);
        $db = DB::connection('tenant');
        $c = $db->table('collectors')->join('users', 'users.id', '=', 'collectors.user_id')->where('collectors.user_id', $userId)->first(['collectors.*', 'users.name', 'users.email', 'users.phone'])
            ?? throw new PermissionException('Unknown collector.');

        return [
            'collector' => ['user_id' => (int) $c->user_id, 'name' => (string) $c->name, 'contact' => (string) ($c->phone ?: $c->email), 'status' => (string) $c->status, 'cash_limit_minor' => (int) $c->cash_limit_minor],
            'cash_minor' => $this->cashOnHand((int) $c->money_account_id),
            'customers' => $db->table('collector_assignments')->join('customers', 'customers.id', '=', 'collector_assignments.customer_id')->where('collector_user_id', $userId)->orderBy('customers.code')
                ->get(['customers.id', 'customers.code', 'customers.name', 'collector_assignments.route'])->map(fn (stdClass $r): array => (array) $r)->all(),
            'settlements' => $this->settlements($userId),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function settlements(?int $userId = null, ?string $status = null): array
    {
        $q = DB::connection('tenant')->table('settlements')->join('users', 'users.id', '=', 'settlements.user_id')->orderByDesc('settlements.id')->limit(100);
        if ($userId !== null) {
            $q->where('settlements.user_id', $userId);
        }
        if ($status !== null) {
            $q->where('settlements.status', $status);
        }

        return array_values($q->get(['settlements.*', 'users.name as user_name'])->map(fn (stdClass $r): array => (array) $r)->all());
    }

    /** @return list<array<string, mixed>> what is waiting for a decision, for the ISP's list */
    public function pendingSettlements(int $actorId): array
    {
        $this->authorizer->ensure($actorId, 'collectors.manage', readOnly: true);

        return $this->settlements(null, 'submitted');
    }

    /** The second person: confirms the cash really arrived, and says where it went. Posts the cash from the collector to that account. */
    public function approveSettlement(int $actorId, int $settlementId, int $toMoneyAccountId): void
    {
        $this->authorizer->ensure($actorId, 'settlements.approve');
        DB::connection('tenant')->transaction(function () use ($actorId, $settlementId, $toMoneyAccountId): void {
            $db = DB::connection('tenant');
            $s = $db->table('settlements')->where('id', $settlementId)->lockForUpdate()->first() ?? throw new PermissionException('Unknown settlement.');
            if ($s->status !== 'submitted') {
                throw new PermissionException('This settlement has already been decided.');
            }
            if ((int) $s->user_id === $actorId) {
                throw new PermissionException('You cannot approve your own settlement.');
            }
            $to = $db->table('money_accounts')->where('id', $toMoneyAccountId)->where('is_active', true)->whereIn('kind', ['cash_drawer', 'bank'])->first()
                ?? throw new PermissionException('Pick the cash drawer or bank the money went into.');
            if ($this->cashOnHand((int) $s->money_account_id) < (int) $s->submitted_minor) {
                throw new PermissionException('The collector no longer holds this much cash (a payment was reversed). Dispute it instead.');
            }
            $ledgerTo = PaymentService::LEDGER[$to->kind] ?? 'CASH_ON_HAND';
            $journal = $this->ledger->post(new JournalData('settlement', $this->clock->today(), "settlement:{$settlementId}", [
                L::debit($ledgerTo, Money::ofMinor((int) $s->submitted_minor), 'money_account', $toMoneyAccountId),
                L::credit('CASH_ON_HAND', Money::ofMinor((int) $s->submitted_minor), 'money_account', (int) $s->money_account_id),
            ], 'settlement', $settlementId, null, $actorId));
            $db->table('settlements')->where('id', $settlementId)->update(['status' => 'approved', 'decided_by' => $actorId, 'decided_at' => $this->clock->nowUtc(),
                'to_money_account_id' => $toMoneyAccountId, 'journal_id' => $journal->id]);
            $this->audit->record($actorId, 'settlement.approved', 'allowed', 'settlement', $settlementId, meta: ['submitted_minor' => (int) $s->submitted_minor, 'difference_minor' => (int) $s->difference_minor]);
        });
    }

    /** The cash did not match or did not arrive. Nothing moves; the money stays on the collector's account until it is sorted out. */
    public function disputeSettlement(int $actorId, int $settlementId, string $reason): void
    {
        $this->authorizer->ensure($actorId, 'settlements.approve');
        if (mb_strlen(trim($reason)) < 3) {
            throw new PermissionException('Say why.');
        }
        $n = DB::connection('tenant')->table('settlements')->where('id', $settlementId)->where('status', 'submitted')->where('user_id', '!=', $actorId)
            ->update(['status' => 'disputed', 'decided_by' => $actorId, 'decided_at' => $this->clock->nowUtc(), 'decision_note' => mb_substr($reason, 0, 255)]);
        if ($n === 0) {
            throw new PermissionException('Nothing to dispute: it is already decided, or it is your own.');
        }
        $this->audit->record($actorId, 'settlement.disputed', 'allowed', 'settlement', $settlementId, reason: $reason);
    }
}
