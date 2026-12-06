<?php

declare(strict_types=1);

namespace App\Domain\Payments\Gateways;

use App\Domain\Payments\PaymentService;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\PermissionException;
use App\Domain\Service\PayLinks;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Psr\Clock\ClockInterface;
use stdClass;

/**
 * "Pay online" from start to finish (docs/11 §৫). The amount is fixed here, on our side. The provider's own answer
 * decides the outcome; the customer's browser and the webhook only tell us when to ask. Asking twice is harmless:
 * the first answer that says "paid" records the money, every later one finds it done.
 */
final class PaymentIntents
{
    private const TTL_MINUTES = 30;

    private const REUSE_MINUTES = 10;

    private const FINAL = ['succeeded', 'test_succeeded'];

    /** The method a payment is recorded under. An aggregator's checkout can be a card or any wallet, so it is "card". */
    private const METHOD = ['bkash' => 'bkash', 'nagad' => 'nagad', 'sslcommerz' => 'card'];

    public function __construct(
        private readonly GatewayAccounts $gateways,
        private readonly GatewayAdapters $adapters,
        private readonly PaymentService $payments,
        private readonly PayLinks $links,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
    ) {}

    /** @return list<string> providers switched on and able to take a payment */
    public function available(): array
    {
        return array_values(array_filter($this->adapters->checkoutProviders(), fn (string $p): bool => $this->gateways->runtime($p) !== null));
    }

    /** Starts (or picks up again) a payment for what the connection owes. Returns where to send the customer. */
    public function start(string $connectionUuid, string $provider, string $scheme): string
    {
        $adapter = $this->adapters->for($provider);
        $runtime = $adapter->supportsCheckout() ? $this->gateways->runtime($provider) : null;
        if ($runtime === null) {
            throw new PermissionException('This way of paying is not available.');
        }
        $db = DB::connection('tenant');
        $conn = $db->table('connections')->where('uuid', $connectionUuid)->first() ?? throw new PermissionException('This link is not valid.');
        $owed = $this->links->owed((int) $conn->id);
        if ($owed <= 0) {
            throw new PermissionException('Nothing is due right now.');
        }

        $again = $db->table('payment_intents')->where('connection_id', $conn->id)->where('provider', $provider)->where('amount_minor', $owed)->where('mode', $runtime['mode'])
            ->where('status', 'redirected')->where('created_at', '>=', $this->utc(-self::REUSE_MINUTES))->whereNotNull('redirect_url')->orderByDesc('id')->first();
        if ($again !== null) {
            return (string) $again->redirect_url;
        }

        $customer = $db->table('customers')->where('id', $conn->customer_id)->first(['id', 'name', 'code', 'phone', 'email']) ?? throw new PermissionException('Unknown customer.');
        $uuid = (string) Str::uuid();
        $now = $this->utc();
        $id = (int) $db->table('payment_intents')->insertGetId([
            'uuid' => $uuid, 'customer_id' => $customer->id, 'connection_id' => $conn->id, 'provider' => $provider, 'mode' => $runtime['mode'], 'amount_minor' => $owed,
            'status' => 'created', 'expires_at' => $this->utc(self::TTL_MINUTES), 'created_at' => $now, 'updated_at' => $now,
        ]);

        try {
            $made = $adapter->create($runtime['credentials'], $runtime['mode'], [
                'uuid' => $uuid, 'amount_minor' => $owed, 'customer_name' => (string) $customer->name, 'customer_code' => (string) $customer->code,
                'customer_phone' => (string) $customer->phone, 'customer_email' => (string) ($customer->email ?: $customer->code.'@'.config('tenancy.base_domain')),
                'return_url' => route('pay.return', ['intent' => $uuid]), 'notify_url' => $this->gateways->webhookUrl($provider, $scheme),
            ]);
        } catch (PermissionException|ConnectionException $e) {
            $db->table('payment_intents')->where('id', $id)->update(['status' => 'failed', 'failure_reason' => 'Could not start at the provider.', 'updated_at' => $this->utc()]);

            throw $e instanceof PermissionException ? $e : new PermissionException('The payment provider is not answering. Please try again in a minute.');
        }
        $db->table('payment_intents')->where('id', $id)->update(['status' => 'redirected', 'provider_ref' => $made['provider_ref'], 'redirect_url' => $made['redirect_url'], 'updated_at' => $this->utc()]);

        return $made['redirect_url'];
    }

    /**
     * Asks the provider what happened to this payment and records it. Safe to call again and again.
     *
     * @param  array<string, string>  $hint
     * @return array{status: string, flag: ?string, connection_uuid: ?string}
     */
    public function process(string $uuid, array $hint = []): array
    {
        $db = DB::connection('tenant');
        $intent = $db->table('payment_intents')->where('uuid', $uuid)->first() ?? throw new PermissionException('This payment is not known.');
        if (in_array($intent->status, self::FINAL, true)) {
            return $this->result($intent);
        }
        $runtime = $this->gateways->runtime((string) $intent->provider, false);
        if ($runtime === null) {
            return $this->result($intent);
        }

        try {
            $v = $this->adapters->for((string) $intent->provider)->verify($runtime['credentials'], (string) $intent->mode, ['uuid' => (string) $intent->uuid, 'amount_minor' => (int) $intent->amount_minor, 'provider_ref' => $intent->provider_ref], $hint);
        } catch (ConnectionException|PermissionException) {
            return $this->result($intent); // we could not ask; the sweep asks again in a few minutes
        }

        return $db->transaction(function () use ($uuid, $v, $runtime, $db): array {
            $intent = $db->table('payment_intents')->where('uuid', $uuid)->lockForUpdate()->first() ?? throw new PermissionException('This payment is not known.');
            if (in_array($intent->status, self::FINAL, true)) {
                return $this->result($intent);
            }
            $now = $this->utc();

            if ($v['status'] === 'pending') {
                $db->table('payment_intents')->where('id', $intent->id)->update(['status' => 'pending', 'updated_at' => $now]);
            } elseif ($v['status'] === 'failed') {
                $db->table('payment_intents')->where('id', $intent->id)->update(['status' => 'failed', 'failure_reason' => mb_substr((string) $v['reason'], 0, 160), 'completed_at' => $now, 'updated_at' => $now]);
            } elseif ($intent->mode === 'sandbox') {
                // a test payment proves the wiring and nothing else: it never reaches the ledger (docs/11 §২ rule 8)
                $db->table('payment_intents')->where('id', $intent->id)->update(['status' => 'test_succeeded', 'provider_trx_id' => $v['trx_id'], 'paid_minor' => $v['amount_minor'], 'completed_at' => $now, 'updated_at' => $now]);
            } else {
                $this->record($intent, $v, $runtime['money_account_id'], $now);
            }

            return $this->result($db->table('payment_intents')->where('id', $intent->id)->first() ?? $intent);
        });
    }

    /**
     * The sweep: ask about every payment still open, then close the ones whose time ran out. Money that arrives
     * after that is still taken (flagged "late"), never turned away.
     *
     * @return array{asked: int, expired: int}
     */
    public function reconcile(): array
    {
        $db = DB::connection('tenant');
        $open = $db->table('payment_intents')->whereIn('status', ['redirected', 'pending'])->where('created_at', '<', $this->utc(-5))->where('created_at', '>', $this->utc(-60 * 24))->pluck('uuid');
        foreach ($open as $uuid) {
            $this->process((string) $uuid);
        }
        $expired = $db->table('payment_intents')->whereIn('status', ['created', 'redirected', 'pending'])->where('expires_at', '<', $this->utc())
            ->update(['status' => 'expired', 'completed_at' => $this->utc(), 'updated_at' => $this->utc()]);

        return ['asked' => $open->count(), 'expired' => $expired];
    }

    /** @return list<array<string, mixed>> */
    public function recent(int $limit = 15): array
    {
        $out = [];
        $rows = DB::connection('tenant')->table('payment_intents')->join('customers', 'customers.id', '=', 'payment_intents.customer_id')
            ->orderByDesc('payment_intents.id')->limit($limit)
            ->get(['payment_intents.uuid', 'payment_intents.provider', 'payment_intents.mode', 'payment_intents.amount_minor', 'payment_intents.paid_minor', 'payment_intents.status', 'payment_intents.flag',
                'payment_intents.failure_reason', 'payment_intents.created_at', 'customers.code as customer']);
        foreach ($rows as $r) {
            $out[] = ['uuid' => $r->uuid, 'provider' => $r->provider, 'mode' => $r->mode, 'amount_minor' => (int) $r->amount_minor, 'paid_minor' => $r->paid_minor === null ? null : (int) $r->paid_minor,
                'status' => $r->status, 'flag' => $r->flag, 'failure_reason' => $r->failure_reason, 'created_at' => $r->created_at, 'customer' => $r->customer];
        }

        return $out;
    }

    /** @param array{status: string, amount_minor: int, trx_id: ?string, reason: ?string} $v */
    private function record(stdClass $intent, array $v, int $moneyAccountId, string $now): void
    {
        $db = DB::connection('tenant');
        $trx = $v['trx_id'] !== null && $v['trx_id'] !== '' ? $v['trx_id'] : (string) $intent->uuid;
        $flag = $v['amount_minor'] !== (int) $intent->amount_minor ? 'amount_mismatch' : (in_array($intent->status, ['expired', 'failed'], true) ? 'late_success' : null);

        $paid = $this->payments->receive(null, (int) $intent->customer_id, $v['amount_minor'], self::METHOD[(string) $intent->provider], 'gateway', $moneyAccountId,
            "gw:{$intent->provider}:{$trx}", $trx, $intent->connection_id === null ? null : (int) $intent->connection_id);
        $db->table('payment_intents')->where('id', $intent->id)->update([
            'status' => 'succeeded', 'flag' => $flag, 'provider_trx_id' => $trx, 'paid_minor' => $v['amount_minor'], 'payment_id' => $paid['payment_id'], 'completed_at' => $now, 'updated_at' => $now,
        ]);
        $this->audit->record(null, 'gateway.payment_received', 'allowed', 'payment', $paid['payment_id'], meta: ['provider' => $intent->provider, 'amount_minor' => $v['amount_minor'], 'flag' => $flag]);
    }

    /** @return array{status: string, flag: ?string, connection_uuid: ?string} */
    private function result(stdClass $intent): array
    {
        $uuid = $intent->connection_id === null ? null : DB::connection('tenant')->table('connections')->where('id', $intent->connection_id)->value('uuid');

        return ['status' => (string) $intent->status, 'flag' => $intent->flag === null ? null : (string) $intent->flag, 'connection_uuid' => $uuid === null ? null : (string) $uuid];
    }

    private function utc(int $addMinutes = 0): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->modify(($addMinutes >= 0 ? '+' : '').$addMinutes.' minutes')->format('Y-m-d H:i:s');
    }
}
