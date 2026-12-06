<?php

declare(strict_types=1);

namespace App\Domain\Payments;

use App\Domain\Billing\BusinessClock;
use App\Domain\Billing\Recharges;
use App\Domain\Core\PhoneNumber;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use App\Domain\Settings\SettingsResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Money that reached an ISP number before we know whose it is (docs/11 §৭). Ingest, check, match, apply.
 * Auto-apply is limited to outcomes that can be undone (wallet credit, extended validity) and to small amounts.
 */
final class IncomingPayments
{
    public function __construct(
        private readonly PaymentService $payments,
        private readonly Recharges $recharges,
        private readonly SettingsResolver $settings,
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly BusinessClock $clock,
    ) {}

    /**
     * Registers a phone that forwards SMS. The token is shown once; only its hash is kept.
     *
     * @return array{id: int, token: string}
     */
    public function registerDevice(int $actorId, string $name, int $moneyAccountId): array
    {
        $this->authorizer->ensure($actorId, 'sms_forwarder.manage');
        $db = DB::connection('tenant');
        $db->table('money_accounts')->where('id', $moneyAccountId)->where('is_active', true)->first() ?? throw new PermissionException('Unknown money account.');
        $token = bin2hex(random_bytes(24));
        $id = (int) $db->table('sms_forwarder_devices')->insertGetId(['name' => mb_substr($name, 0, 80), 'money_account_id' => $moneyAccountId, 'token_hash' => hash('sha256', $token), 'created_at' => $this->clock->nowUtc()]);
        $this->audit->record($actorId, 'sms_forwarder.registered', 'allowed', 'sms_forwarder_device', $id, meta: ['name' => $name]);

        return ['id' => $id, 'token' => $token];
    }

    public function deviceFor(string $token): ?stdClass
    {
        $row = DB::connection('tenant')->table('sms_forwarder_devices')->where('token_hash', hash('sha256', $token))->where('is_active', true)->first();
        if ($row !== null) {
            DB::connection('tenant')->table('sms_forwarder_devices')->where('id', $row->id)->update(['last_seen_at' => $this->clock->nowUtc()]);
        }

        return $row;
    }

    /**
     * One forwarded SMS.
     *
     * @return array{status: string, incoming_id: int|null}
     */
    public function ingestSms(stdClass $device, string $sender, string $body, ?CarbonImmutable $smsTime = null): array
    {
        $provider = SmsParser::providerFor($sender);
        if ($provider === null) {
            $this->audit->record(null, 'sms_forward.sender_rejected', 'denied', 'sms_forwarder_device', (int) $device->id, meta: ['sender' => mb_substr($sender, 0, 30)]);

            return ['status' => 'rejected_sender', 'incoming_id' => null];
        }
        $parsed = SmsParser::parse($provider, $body);
        if ($parsed === null) {
            $this->audit->record(null, 'sms_forward.unparsed', 'denied', 'sms_forwarder_device', (int) $device->id, reason: 'unknown_format', meta: ['provider' => $provider, 'hash' => hash('sha256', $body)]);

            return ['status' => 'unparsed', 'incoming_id' => null];
        }

        return DB::connection('tenant')->transaction(function () use ($device, $parsed, $provider, $smsTime, $body): array {
            $db = DB::connection('tenant');
            $accountId = $device->money_account_id === null ? null : (int) $device->money_account_id;
            if ($db->table('incoming_payments')->where('provider', $provider)->where('trx_id', $parsed['trx_id'])->exists()) {
                $this->audit->record(null, 'sms_forward.duplicate', 'allowed', 'incoming_payment', null, meta: ['provider' => $provider, 'trx_id' => $parsed['trx_id']]);

                return ['status' => 'duplicate', 'incoming_id' => null];
            }
            $chain = $this->chainStatus($accountId, $parsed['type'], $parsed['amount_minor'], $parsed['balance_minor']);
            $id = (int) $db->table('incoming_payments')->insertGetId([
                'provider' => $provider, 'trx_id' => $parsed['trx_id'], 'amount_minor' => $parsed['amount_minor'], 'sender_msisdn' => $parsed['sender'],
                'received_at' => ($smsTime ?? $this->clock->now())->utc()->format('Y-m-d H:i:s'),
                'raw' => json_encode(['body' => mb_substr($body, 0, 500), 'type' => $parsed['type'], 'reference' => $parsed['reference']], JSON_THROW_ON_ERROR),
                'source' => 'sms_forward', 'status' => $parsed['type'] === 'credit' ? 'unmatched' : 'rejected', 'match_reason' => $parsed['type'] === 'credit' ? null : 'outgoing money',
                'money_account_id' => $accountId, 'balance_after_minor' => $parsed['balance_minor'], 'chain_status' => $chain, 'device_id' => $device->id,
                'parser_version' => SmsParser::VERSION, 'created_at' => $this->clock->nowUtc(),
            ]);
            if ($parsed['type'] !== 'credit') {
                return ['status' => 'recorded_debit', 'incoming_id' => $id];
            }
            if ($chain === 'broken') {
                $this->audit->record(null, 'sms_forward.chain_broken', 'denied', 'incoming_payment', $id, reason: 'balance_chain', meta: ['money_account_id' => $accountId]);
            }
            $this->match($id);

            return ['status' => (string) $db->table('incoming_payments')->where('id', $id)->value('status'), 'incoming_id' => $id];
        });
    }

    /** Scores the likely customer and, when sure enough and safe, applies the money. */
    public function match(int $incomingId): void
    {
        $db = DB::connection('tenant');
        $in = $db->table('incoming_payments')->where('id', $incomingId)->lockForUpdate()->first() ?? throw new PermissionException('Unknown incoming payment.');
        if ($in->status !== 'unmatched') {
            return;
        }
        $raw = json_decode((string) $in->raw, true) ?: [];
        $reference = isset($raw['reference']) ? (string) $raw['reference'] : null;
        [$customerId, $confidence, $reason] = $this->score($in, $reference);
        $db->table('incoming_payments')->where('id', $incomingId)->update(['matched_customer_id' => $customerId, 'match_confidence' => $confidence, 'match_reason' => $reason]);
        $threshold = $this->settings->int('payment.trx.auto_match_threshold');
        $max = $this->settings->int('payment.trx.auto_apply_max_minor');
        $chainOk = $this->settings->get('payment.sms_forwarder.balance_chain') === 'off' || $in->chain_status !== 'broken';
        if ($customerId !== null && $confidence >= $threshold && (int) $in->amount_minor <= $max && $chainOk && $in->money_account_id !== null) {
            $this->apply($incomingId, $customerId, null, 'auto_matched', null);
        }
    }

    /**
     * Staff picks the customer. $remember keeps the sender number so next time it matches by itself.
     *
     * @return array{payment_id: int, receipt_no: string, allocated_minor: int, wallet_minor: int, recharges: int, duplicate: bool}
     */
    public function manualMatch(int $actorId, int $incomingId, int $customerId, ?int $targetConnectionId = null, bool $remember = false): array
    {
        $this->authorizer->ensure($actorId, 'unmatched.match');

        return DB::connection('tenant')->transaction(function () use ($actorId, $incomingId, $customerId, $targetConnectionId, $remember): array {
            $in = DB::connection('tenant')->table('incoming_payments')->where('id', $incomingId)->lockForUpdate()->first() ?? throw new PermissionException('Unknown incoming payment.');
            if (! in_array($in->status, ['unmatched', 'conflict'], true)) {
                throw new PermissionException('This payment has already been handled.');
            }
            if ($in->money_account_id === null) {
                throw new PermissionException('This payment has no money account; set one first.');
            }
            $result = $this->apply($incomingId, $customerId, $targetConnectionId, 'manual_matched', $actorId);
            if ($remember && $in->sender_msisdn !== null) {
                DB::connection('tenant')->table('customer_payment_numbers')->insertOrIgnore(['customer_id' => $customerId, 'method' => $in->provider, 'number' => $in->sender_msisdn,
                    'label' => 'learned', 'created_at' => $this->clock->nowUtc()]);
            }

            return $result;
        });
    }

    public function reject(int $actorId, int $incomingId, string $reason): void
    {
        $this->authorizer->ensure($actorId, 'unmatched.match');
        $n = DB::connection('tenant')->table('incoming_payments')->where('id', $incomingId)->whereIn('status', ['unmatched', 'conflict'])
            ->update(['status' => 'rejected', 'match_reason' => mb_substr($reason, 0, 120)]);
        if ($n === 0) {
            throw new PermissionException('This payment has already been handled.');
        }
        $this->audit->record($actorId, 'incoming_payment.rejected', 'allowed', 'incoming_payment', $incomingId, meta: ['reason' => $reason]);
    }

    /** @return array<int, array<string, mixed>> the queue staff work through */
    public function queue(int $actorId, int $limit = 100): array
    {
        $this->authorizer->ensure($actorId, 'unmatched.view', readOnly: true);

        return DB::connection('tenant')->table('incoming_payments')->leftJoin('customers', 'customers.id', '=', 'incoming_payments.matched_customer_id')
            ->whereIn('incoming_payments.status', ['unmatched', 'conflict'])->orderBy('incoming_payments.received_at')->limit($limit)
            ->get(['incoming_payments.id', 'incoming_payments.provider', 'incoming_payments.trx_id', 'incoming_payments.amount_minor', 'incoming_payments.sender_msisdn', 'incoming_payments.received_at',
                'incoming_payments.status', 'incoming_payments.chain_status', 'incoming_payments.match_confidence', 'incoming_payments.match_reason', 'incoming_payments.matched_customer_id',
                'customers.name as suggested', 'customers.code as suggested_code'])
            ->map(fn (stdClass $r): array => (array) $r)->all();
    }

    /** @return array{payment_id: int, receipt_no: string, allocated_minor: int, wallet_minor: int, recharges: int, duplicate: bool} */
    private function apply(int $incomingId, int $customerId, ?int $targetConnectionId, string $status, ?int $actorId): array
    {
        $db = DB::connection('tenant');
        $in = $db->table('incoming_payments')->where('id', $incomingId)->first() ?? throw new PermissionException('Unknown incoming payment.');
        $result = $this->payments->receive($actorId, $customerId, (int) $in->amount_minor, (string) $in->provider, 'sms_match', (int) $in->money_account_id, "incoming:{$incomingId}",
            (string) $in->trx_id, $targetConnectionId, [], null, $in->sender_msisdn === null ? null : (string) $in->sender_msisdn, CarbonImmutable::parse((string) $in->received_at, 'UTC'));
        $db->table('incoming_payments')->where('id', $incomingId)->update(['status' => 'applied', 'matched_customer_id' => $customerId, 'payment_id' => $result['payment_id'],
            'match_reason' => $status === 'auto_matched' ? ($in->match_reason ?? 'auto') : 'matched by staff']);

        return $result;
    }

    /** @return array{0: int|null, 1: int, 2: string} [customer, confidence, why] */
    private function score(stdClass $in, ?string $reference): array
    {
        $db = DB::connection('tenant');
        if ($reference !== null) {
            $ref = mb_strtolower($reference);
            $byRef = $db->table('customers')->whereRaw('LOWER(code) = ?', [$ref])->pluck('id')->all();
            if ($byRef === []) {
                $byRef = $db->table('connections')->whereRaw('LOWER(pppoe_username) = ?', [$ref])->pluck('customer_id')->unique()->values()->all();
            }
            if (count($byRef) === 1) {
                $c = (int) $byRef[0];

                return [$c, $this->expectedMatches($c, (int) $in->amount_minor) ? 99 : 80, 'reference '.$reference];
            }
        }
        if ($in->sender_msisdn !== null) {
            $phone = PhoneNumber::normalize((string) $in->sender_msisdn) ?? (string) $in->sender_msisdn;
            $found = array_merge(
                $db->table('customers')->where('phone', $phone)->orWhere('phone_alt', $phone)->pluck('id')->all(),
                $db->table('customer_payment_numbers')->where('method', $in->provider)->whereIn('number', [$phone, (string) $in->sender_msisdn])->pluck('customer_id')->all(),
            );
            $ids = array_values(array_unique(array_map(fn ($v): int => (int) $v, $found)));
            if (count($ids) === 1) {
                return [$ids[0], $this->expectedMatches($ids[0], (int) $in->amount_minor) ? 95 : 70, 'sender number'];
            }
            if (count($ids) > 1) {
                $fits = array_values(array_filter($ids, fn (int $c): bool => $this->expectedMatches($c, (int) $in->amount_minor)));

                return [count($fits) === 1 ? $fits[0] : null, count($fits) === 1 ? 60 : 0, 'number shared by '.count($ids).' customers'];
            }
        }

        return [null, 0, 'no match'];
    }

    /** Does the amount equal what this customer owes, or a recharge price (or a few of them)? */
    private function expectedMatches(int $customerId, int $amount): bool
    {
        $db = DB::connection('tenant');
        $owed = (int) $db->table('invoices')->where('customer_id', $customerId)->whereIn('status', ['issued', 'partial'])
            ->selectRaw('COALESCE(SUM(total_minor - paid_minor - credited_minor - written_off_minor), 0) as o')->value('o');
        if ($owed > 0 && $amount === $owed) {
            return true;
        }
        $max = $this->settings->bool('validity.allow_multi_period') ? $this->settings->int('validity.max_advance_months') : 1;
        foreach ($db->table('connections')->where('customer_id', $customerId)->where('billing_type', 'recharge')->where('status', 'active')->pluck('id') as $connId) {
            $total = $this->recharges->quote((int) $connId)['total'];
            for ($m = 1; $m <= $max; $m++) {
                if ($total > 0 && $amount === $total * $m) {
                    return true;
                }
            }
        }

        return false;
    }

    /** "Previous balance ± this amount must equal this balance" (docs/11 §৭.৪). A fake or missing SMS breaks the chain. */
    private function chainStatus(?int $accountId, string $type, int $amount, ?int $balance): string
    {
        if ($accountId === null || $balance === null) {
            return 'unknown';
        }
        $prev = DB::connection('tenant')->table('incoming_payments')->where('money_account_id', $accountId)->whereNotNull('balance_after_minor')->orderByDesc('id')->first();
        if ($prev === null) {
            return 'unknown';
        }
        $expected = (int) $prev->balance_after_minor + ($type === 'credit' ? $amount : -$amount);

        return $expected === $balance ? 'ok' : 'broken';
    }
}
