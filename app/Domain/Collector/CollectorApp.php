<?php

declare(strict_types=1);

namespace App\Domain\Collector;

use App\Domain\Billing\BusinessClock;
use App\Domain\Billing\Taka;
use App\Domain\Payments\PaymentService;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\PermissionException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * What a collector's phone does (docs/13 §১২). Every call is about the signed-in collector's own customers and own cash;
 * who the collector is comes from the `collectors` row, never from the request.
 */
final class CollectorApp
{
    /** How long a phone may keep a payment before sending it (docs/09 `collector.offline.max_hours`). */
    public const OFFLINE_MAX_HOURS = 72;

    public function __construct(
        private readonly Collectors $collectors,
        private readonly PaymentService $payments,
        private readonly AuditLogger $audit,
        private readonly BusinessClock $clock,
    ) {}

    /** The collector this login is, or null for anyone else or a suspended collector. */
    public function membership(int $userId): ?stdClass
    {
        return DB::connection('tenant')->table('collectors')->join('users', 'users.id', '=', 'collectors.user_id')->join('money_accounts', 'money_accounts.id', '=', 'collectors.money_account_id')
            ->where('collectors.user_id', $userId)->where('collectors.status', 'active')->where('users.status', 'active')->where('money_accounts.is_active', true)
            ->first(['collectors.user_id', 'collectors.money_account_id', 'collectors.cash_limit_minor', 'users.name']);
    }

    /** @return array<string, mixed> */
    public function home(stdClass $m): array
    {
        $db = DB::connection('tenant');
        $uid = (int) $m->user_id;
        $dues = $db->table('invoices')->whereIn('status', ['issued', 'partial'])->selectRaw('customer_id, sum(total_minor - paid_minor) as due')->groupBy('customer_id')->pluck('due', 'customer_id');
        $customers = $db->table('collector_assignments')->join('customers', 'customers.id', '=', 'collector_assignments.customer_id')->where('collector_user_id', $uid)->orderBy('collector_assignments.route')->orderBy('customers.name')
            ->get(['customers.id', 'customers.code', 'customers.name', 'customers.phone', 'customers.address', 'collector_assignments.route'])
            ->map(fn (stdClass $c): array => (array) $c + ['due_minor' => (int) ($dues[$c->id] ?? 0)])->all();
        $cash = $this->collectors->cashOnHand((int) $m->money_account_id);
        $today = $this->clock->today()->toDateString();

        return [
            'name' => (string) $m->name,
            'cash_minor' => $cash,
            'cash_limit_minor' => (int) $m->cash_limit_minor,
            'customers' => $customers,
            'today' => $db->table('payments')->join('customers', 'customers.id', '=', 'payments.customer_id')->where('payments.received_by', $uid)->where('payments.channel', 'collector')
                ->where('payments.business_date', $today)->orderByDesc('payments.id')->limit(50)->get(['payments.receipt_no', 'payments.amount_minor', 'payments.status', 'customers.name'])->map(fn (stdClass $r): array => (array) $r)->all(),
            'open_settlement' => $db->table('settlements')->where('user_id', $uid)->where('status', 'submitted')->first(['id', 'submitted_minor', 'submitted_at']),
            'settlements' => $db->table('settlements')->where('user_id', $uid)->orderByDesc('id')->limit(5)->get(['id', 'submitted_minor', 'difference_minor', 'status', 'submitted_at'])->map(fn (stdClass $r): array => (array) $r)->all(),
        ];
    }

    /**
     * Takes cash from one of the collector's own customers. `$clientUuid` makes a resend harmless: the same uuid is the same payment.
     *
     * @return array{receipt_no: string, amount_minor: int, duplicate: bool}
     */
    public function receive(stdClass $m, int $customerId, int $amountMinor, string $clientUuid, ?CarbonImmutable $receivedAt = null, ?string $note = null): array
    {
        $uid = (int) $m->user_id;
        $db = DB::connection('tenant');
        if (! $db->table('collector_assignments')->where('collector_user_id', $uid)->where('customer_id', $customerId)->exists()) {
            throw new PermissionException('This customer is not on your list.');
        }
        if (! Str::isUuid($clientUuid)) {
            throw new PermissionException('Bad payment id.');
        }
        $key = 'collector:'.$clientUuid;
        $seen = $db->table('payments')->where('idempotency_key', $key)->first();
        if ($seen === null) {
            if ($receivedAt !== null && $receivedAt->lessThan($this->clock->now()->modify('-'.self::OFFLINE_MAX_HOURS.' hours'))) {
                throw new PermissionException(__('This payment was taken more than :hours hours ago. Tell the ISP; it cannot be sent from the phone.', ['hours' => self::OFFLINE_MAX_HOURS]));
            }
            $limit = (int) $m->cash_limit_minor;
            if ($limit > 0 && $this->collectors->cashOnHand((int) $m->money_account_id) + $amountMinor > $limit) {
                throw new PermissionException('You are holding the most cash allowed. Hand it over to the ISP first.');
            }
        }
        $r = $this->payments->receive($uid, $customerId, $amountMinor, 'cash', 'collector', (int) $m->money_account_id, $key, receivedAt: $receivedAt, notes: $note);

        return ['receipt_no' => $r['receipt_no'], 'amount_minor' => $amountMinor, 'duplicate' => $r['duplicate']];
    }

    /**
     * What a phone collected while it had no signal, sent in one go. Each line succeeds or fails on its own; sending the same batch again
     * returns the first answer. A line that fails is reported, never silently dropped.
     *
     * @param  list<array{client_uuid: string, customer_id: int, amount_taka: string, received_at: string}>  $items
     * @return list<array{client_uuid: string, ok: bool, receipt_no?: string, error?: string}>
     */
    public function sync(stdClass $m, string $batchUuid, array $items): array
    {
        $db = DB::connection('tenant');
        $hash = hash('sha256', json_encode($items, JSON_THROW_ON_ERROR));
        $prior = $db->table('offline_sync_batches')->where('client_batch_uuid', $batchUuid)->first();
        if ($prior !== null) {
            if ((int) $prior->user_id !== (int) $m->user_id || $prior->payload_hash !== $hash) {
                throw new PermissionException('This batch id was already used for something else.');
            }

            return json_decode((string) $prior->result, true, 512, JSON_THROW_ON_ERROR);
        }
        $out = [];
        foreach ($items as $i) {
            try {
                $r = $this->receive($m, (int) $i['customer_id'], Taka::toMinor($i['amount_taka']), $i['client_uuid'], CarbonImmutable::parse($i['received_at']), 'offline');
                $out[] = ['client_uuid' => $i['client_uuid'], 'ok' => true, 'receipt_no' => $r['receipt_no']];
            } catch (PermissionException|\InvalidArgumentException $e) {
                $out[] = ['client_uuid' => $i['client_uuid'], 'ok' => false, 'error' => $e->getMessage()];
            }
        }
        $db->table('offline_sync_batches')->insert(['user_id' => $m->user_id, 'client_batch_uuid' => $batchUuid, 'payload_hash' => $hash, 'result' => json_encode($out, JSON_THROW_ON_ERROR), 'received_at' => $this->clock->nowUtc()]);
        $this->audit->record((int) $m->user_id, 'collector.synced', 'allowed', 'user', (int) $m->user_id, meta: ['items' => count($items), 'failed' => count(array_filter($out, fn (array $o): bool => ! $o['ok']))]);

        return $out;
    }

    /** Hands the cash over: counts it and tells the ISP how much. Nothing moves in the books until a second person approves. */
    public function submitSettlement(stdClass $m, string $countedTaka, ?string $note): int
    {
        $counted = Taka::toMinor($countedTaka);
        $uid = (int) $m->user_id;

        return DB::connection('tenant')->transaction(function () use ($m, $uid, $counted, $note): int {
            $db = DB::connection('tenant');
            $db->table('collectors')->where('user_id', $uid)->lockForUpdate()->first();
            if ($db->table('settlements')->where('user_id', $uid)->where('status', 'submitted')->exists()) {
                throw new PermissionException('You already handed over cash that the ISP has not confirmed yet.');
            }
            $expected = $this->collectors->cashOnHand((int) $m->money_account_id);
            if ($counted <= 0 || $counted > $expected) {
                throw new PermissionException('Hand over more than zero and not more than the cash you hold.');
            }
            $id = (int) $db->table('settlements')->insertGetId(['user_id' => $uid, 'money_account_id' => $m->money_account_id, 'expected_minor' => $expected, 'submitted_minor' => $counted,
                'difference_minor' => $counted - $expected, 'status' => 'submitted', 'note' => $note === null ? null : mb_substr($note, 0, 255), 'submitted_at' => $this->clock->nowUtc()]);
            $this->audit->record($uid, 'settlement.submitted', 'allowed', 'settlement', $id, meta: ['expected_minor' => $expected, 'submitted_minor' => $counted]);

            return $id;
        });
    }
}
