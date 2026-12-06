<?php

declare(strict_types=1);

namespace App\Domain\Payments;

use App\Domain\Encryption\TenantCipher;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\FieldMask;
use App\Domain\Permissions\PermissionException;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

/** Where money physically sits (drawer, wallet number, bank, collector). Payments will point at one of these. */
final class MoneyAccounts
{
    public const KINDS = ['cash_drawer', 'bkash', 'nagad', 'rocket', 'bank', 'collector'];

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly TenantCipher $cipher,
        private readonly ClockInterface $clock,
    ) {}

    public function create(int $actorId, string $code, string $name, string $kind, ?string $identifier = null, ?int $ownerUserId = null): int
    {
        $this->authorizer->ensure($actorId, 'settings.payments');
        if (! in_array($kind, self::KINDS, true)) {
            throw new PermissionException("Unknown money account kind {$kind}.");
        }
        if (DB::connection('tenant')->table('money_accounts')->where('code', $code)->exists()) {
            throw new PermissionException("Money account {$code} already exists.");
        }
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $id = (int) DB::connection('tenant')->table('money_accounts')->insertGetId([
            'code' => $code, 'name' => $name, 'kind' => $kind, 'owner_user_id' => $ownerUserId,
            'identifier_encrypted' => $identifier === null ? null : $this->cipher->encrypt($identifier),
            'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->audit->record($actorId, 'money_account.created', 'allowed', 'money_account', $id, meta: ['code' => $code, 'kind' => $kind]);

        return $id;
    }

    /** @return array<int, array{id: int, code: string, name: string, kind: string, identifier: ?string}> identifier is masked */
    public function list(): array
    {
        return DB::connection('tenant')->table('money_accounts')->where('is_active', true)->orderBy('code')->get()->map(function ($r): array {
            $plain = $r->identifier_encrypted === null ? null : $this->cipher->decrypt((string) $r->identifier_encrypted);

            return ['id' => (int) $r->id, 'code' => $r->code, 'name' => $r->name, 'kind' => $r->kind,
                'identifier' => $plain === null ? null : FieldMask::phone($plain)];
        })->values()->all();
    }
}
