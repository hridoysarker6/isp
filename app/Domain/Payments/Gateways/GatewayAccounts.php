<?php

declare(strict_types=1);

namespace App\Domain\Payments\Gateways;

use App\Domain\Encryption\TenantCipher;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Psr\Clock\ClockInterface;
use stdClass;

/**
 * An ISP's own merchant accounts at bKash, Nagad and SSLCommerz. Secrets are encrypted with the ISP's key and are
 * never sent back to the browser: the page only learns which fields are filled in. A provider can be switched on only
 * after the keys that are saved right now have passed a check.
 */
final class GatewayAccounts
{
    private const PERMISSION = 'gateways.configure';

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly TenantCipher $cipher,
        private readonly ConnectionCheck $check,
        private readonly TenantContext $context,
        private readonly ClockInterface $clock,
    ) {}

    /**
     * @return list<array{provider: string, label: string, mode: string, is_enabled: bool, money_account_id: ?int, filled: array<string, bool>, plain: array<string, string>, last_checked_at: ?string, last_check_ok: ?bool, last_check_message: ?string, webhook_url: ?string}>
     */
    public function list(int $actorId, string $baseDomain, string $scheme = 'https'): array
    {
        $this->authorizer->ensure($actorId, self::PERMISSION, readOnly: true);
        $rows = DB::connection('tenant')->table('gateway_accounts')->get()->keyBy('provider');
        $out = [];
        foreach (GatewayCatalog::providers() as $code => $def) {
            $row = $rows->get($code);
            $creds = $row === null ? [] : $this->credentials($row);
            $out[] = [
                'provider' => $code, 'label' => $def['label'], 'mode' => $row->mode ?? 'sandbox', 'is_enabled' => (bool) ($row->is_enabled ?? false),
                'money_account_id' => $row?->money_account_id === null ? null : (int) $row->money_account_id,
                'filled' => array_map(fn (string $f): bool => ($creds[$f] ?? '') !== '', array_combine(GatewayCatalog::fieldKeys($code), GatewayCatalog::fieldKeys($code))),
                // only the non-secret fields come back, so the form can show what is already there
                'plain' => array_filter($creds, fn (string $v, string $f): bool => ! GatewayCatalog::isSecret($code, $f), ARRAY_FILTER_USE_BOTH),
                'last_checked_at' => $row?->last_checked_at, 'last_check_ok' => $row?->last_check_ok === null ? null : (bool) $row->last_check_ok,
                'last_check_message' => $row?->last_check_message,
                'webhook_url' => $row?->webhook_token_encrypted === null ? null : "{$scheme}://{$baseDomain}/hooks/{$code}/".$this->cipher->decrypt((string) $row->webhook_token_encrypted),
            ];
        }

        return $out;
    }

    /**
     * Saves what was typed. A blank secret keeps the old one, so nobody has to retype a password to change a mode.
     * Any change to the keys or the mode switches the provider off until it is checked again.
     *
     * @param  array<string, string|null>  $input
     */
    public function save(int $actorId, string $provider, string $mode, array $input, ?int $moneyAccountId): void
    {
        $this->authorizer->ensure($actorId, self::PERMISSION);
        $this->known($provider);
        if (! in_array($mode, GatewayCatalog::MODES, true)) {
            throw new PermissionException('Pick sandbox or live.');
        }
        if ($moneyAccountId !== null && ! DB::connection('tenant')->table('money_accounts')->where('id', $moneyAccountId)->where('is_active', true)->exists()) {
            throw new PermissionException('That money account does not exist.');
        }

        $row = DB::connection('tenant')->table('gateway_accounts')->where('provider', $provider)->first();
        $old = $row === null ? [] : $this->credentials($row);
        $new = [];
        foreach (GatewayCatalog::fieldKeys($provider) as $field) {
            $typed = trim((string) ($input[$field] ?? ''));
            $new[$field] = $typed !== '' ? $typed : ($old[$field] ?? '');
        }
        $changed = $new !== $old || ($row->mode ?? null) !== $mode;
        $now = $this->now();

        $values = [
            'mode' => $mode, 'credentials_encrypted' => $this->cipher->encrypt(json_encode($new, JSON_THROW_ON_ERROR)),
            'money_account_id' => $moneyAccountId, 'updated_at' => $now,
        ];
        if ($changed) {
            $values += ['is_enabled' => false, 'last_checked_at' => null, 'last_check_ok' => null, 'last_check_message' => null];
        }
        if ($row === null) {
            $id = (int) DB::connection('tenant')->table('gateway_accounts')->insertGetId($values + ['provider' => $provider, 'is_enabled' => false, 'created_at' => $now]);
            $this->newWebhookToken($provider);
        } else {
            $id = (int) $row->id;
            DB::connection('tenant')->table('gateway_accounts')->where('id', $id)->update($values);
        }
        // never the keys themselves in the audit log, only which fields were touched
        $this->audit->record($actorId, 'gateway.saved', 'allowed', 'gateway_account', $id, meta: ['provider' => $provider, 'mode' => $mode, 'changed' => $changed]);
    }

    /** @return array{ok: bool, message: string} */
    public function test(int $actorId, string $provider): array
    {
        $this->authorizer->ensure($actorId, self::PERMISSION);
        $row = $this->row($provider);
        $result = $this->check->run($provider, (string) $row->mode, $this->credentials($row));
        DB::connection('tenant')->table('gateway_accounts')->where('id', $row->id)->update([
            'last_checked_at' => $this->now(), 'last_check_ok' => $result['ok'], 'last_check_message' => $result['message'], 'updated_at' => $this->now(),
        ]);
        $this->audit->record($actorId, 'gateway.tested', $result['ok'] ? 'allowed' : 'denied', 'gateway_account', (int) $row->id, meta: ['provider' => $provider, 'mode' => $row->mode]);

        return $result;
    }

    public function setEnabled(int $actorId, string $provider, bool $enabled): void
    {
        $this->authorizer->ensure($actorId, self::PERMISSION);
        $row = $this->row($provider);
        if ($enabled && ! (bool) $row->last_check_ok) {
            throw new PermissionException('Test the connection first. It must pass before customers can pay this way.');
        }
        if ($enabled && $row->money_account_id === null) {
            throw new PermissionException('Choose the money account this provider pays into.');
        }
        DB::connection('tenant')->table('gateway_accounts')->where('id', $row->id)->update(['is_enabled' => $enabled, 'updated_at' => $this->now()]);
        $this->audit->record($actorId, $enabled ? 'gateway.enabled' : 'gateway.disabled', 'allowed', 'gateway_account', (int) $row->id, meta: ['provider' => $provider, 'mode' => $row->mode]);
    }

    /** A new secret address for the provider's callbacks; the old one stops working at once. */
    public function rotateWebhook(int $actorId, string $provider): void
    {
        $this->authorizer->ensure($actorId, self::PERMISSION);
        $row = $this->row($provider);
        $this->newWebhookToken($provider);
        $this->audit->record($actorId, 'gateway.webhook_rotated', 'allowed', 'gateway_account', (int) $row->id, meta: ['provider' => $provider]);
    }

    /**
     * What the system needs to charge through a provider, without a signed-in person: the switched-on account only.
     *
     * @return array{mode: string, credentials: array<string, string>, money_account_id: int}|null
     */
    public function runtime(string $provider, bool $enabledOnly = true): ?array
    {
        $row = DB::connection('tenant')->table('gateway_accounts')->where('provider', $provider)->when($enabledOnly, fn ($q) => $q->where('is_enabled', true))->first();
        if ($row === null || $row->money_account_id === null) {
            return null;
        }

        return ['mode' => (string) $row->mode, 'credentials' => $this->credentials($row), 'money_account_id' => (int) $row->money_account_id];
    }

    /** The address the provider calls; the secret part says which ISP it is. */
    public function webhookUrl(string $provider, string $scheme): ?string
    {
        $row = DB::connection('tenant')->table('gateway_accounts')->where('provider', $provider)->first();

        return $row?->webhook_token_encrypted === null ? null : "{$scheme}://".config('tenancy.central_host')."/hooks/{$provider}/".$this->cipher->decrypt((string) $row->webhook_token_encrypted);
    }

    private function newWebhookToken(string $provider): void
    {
        $token = Str::random(48);
        DB::connection('tenant')->table('gateway_accounts')->where('provider', $provider)->update(['webhook_token_encrypted' => $this->cipher->encrypt($token)]);
        DB::connection('central')->table('gateway_webhook_routes')->updateOrInsert(
            ['tenant_id' => $this->context->current()->id, 'provider' => $provider],
            ['token_hash' => hash('sha256', $token), 'created_at' => $this->now()],
        );
    }

    private function known(string $provider): void
    {
        if (! GatewayCatalog::exists($provider)) {
            throw new PermissionException('Unknown payment provider.');
        }
    }

    private function row(string $provider): stdClass
    {
        $this->known($provider);

        return DB::connection('tenant')->table('gateway_accounts')->where('provider', $provider)->first()
            ?? throw new PermissionException('Save the details for this provider first.');
    }

    /** @return array<string, string> */
    private function credentials(stdClass $row): array
    {
        if ($row->credentials_encrypted === null) {
            return [];
        }
        /** @var array<string, string> $data */
        $data = json_decode($this->cipher->decrypt((string) $row->credentials_encrypted), true, 8, JSON_THROW_ON_ERROR);

        return $data;
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
