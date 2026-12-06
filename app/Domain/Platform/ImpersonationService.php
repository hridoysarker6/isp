<?php

declare(strict_types=1);

namespace App\Domain\Platform;

use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\PermissionException;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Psr\Clock\ClockInterface;

/**
 * Support staff look at an ISP's screens as its owner would, read-only, for a short time, with a
 * reason that the ISP itself can see in its audit log (docs/13 §১১).
 */
final class ImpersonationService
{
    public const MINUTES = 30;

    private const TOKEN_SECONDS = 60;

    public function __construct(
        private readonly ClockInterface $clock,
        private readonly PlatformAudit $audit,
        private readonly TenantContext $context,
        private readonly AuditLogger $tenantAudit,
    ) {}

    /** @return string one-time token to hand to the tenant host */
    public function start(PlatformUser $actor, Tenant $tenant, string $reason, ?string $ticketRef, bool $ownerConsent, ?string $ip): string
    {
        if (! PlatformGate::allows($actor->role, 'impersonate')) {
            $this->audit->record($actor->id, 'impersonation.start', 'denied', $tenant->id, ['reason' => 'role'], $ip);
            throw new PermissionException('Your role cannot enter an ISP account.');
        }
        if (trim($reason) === '' || ($ticketRef === null || trim($ticketRef) === '') && ! $ownerConsent) {
            throw new PermissionException('A reason and either a support ticket or the owner\'s consent are required.');
        }
        if ($tenant->status === 'terminated' || $tenant->status === 'provisioning') {
            throw new PermissionException('This ISP account cannot be entered right now.');
        }

        $now = $this->now();
        $token = Str::random(48);
        DB::connection('central')->table('impersonation_logs')->insert([
            'platform_user_id' => $actor->id, 'tenant_id' => $tenant->id, 'reason' => mb_substr($reason, 0, 255),
            'ticket_ref' => $ticketRef, 'owner_consent' => $ownerConsent, 'token_hash' => hash('sha256', $token),
            'token_expires_at' => $now->modify('+'.self::TOKEN_SECONDS.' seconds')->format('Y-m-d H:i:s'),
            'expires_at' => $now->modify('+'.self::MINUTES.' minutes')->format('Y-m-d H:i:s'),
            'ip' => $ip, 'created_at' => $now->format('Y-m-d H:i:s'),
        ]);
        $this->audit->record($actor->id, 'impersonation.start', 'allowed', $tenant->id, ['reason' => $reason, 'ticket' => $ticketRef, 'owner_consent' => $ownerConsent], $ip);

        return $token;
    }

    /**
     * Called on the tenant host. Returns the owner user id to sign in as and the log row, or throws.
     *
     * @return array{user_id: int, log_id: int, expires_at: int}
     */
    public function redeem(string $token): array
    {
        $db = DB::connection('central');
        $current = $this->context->current();
        $now = $this->now();

        $row = $db->table('impersonation_logs')->where('token_hash', hash('sha256', $token))->first();
        if ($row === null || (int) $row->tenant_id !== $current->id || $row->token_used_at !== null || $row->token_expires_at < $now->format('Y-m-d H:i:s')) {
            throw new PermissionException('This support link is invalid or has expired.');
        }
        // single use, even under a double click
        $claimed = $db->table('impersonation_logs')->where('id', $row->id)->whereNull('token_used_at')
            ->update(['token_used_at' => $now->format('Y-m-d H:i:s'), 'started_at' => $now->format('Y-m-d H:i:s')]);
        if ($claimed !== 1) {
            throw new PermissionException('This support link is invalid or has expired.');
        }

        $ownerId = (int) DB::connection('tenant')->table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->join('users', 'users.id', '=', 'user_roles.user_id')->where('roles.code', 'owner')->where('users.status', 'active')->orderBy('users.id')->value('users.id');
        if ($ownerId === 0) {
            throw new PermissionException('This ISP has no active owner to view as.');
        }

        $who = (string) $db->table('platform_users')->where('id', $row->platform_user_id)->value('name');
        $this->tenantAudit->record($ownerId, 'platform.impersonation.started', 'allowed', 'tenant', $current->id, via: 'system', reason: $row->reason,
            meta: ['platform_user' => $who, 'ticket' => $row->ticket_ref, 'owner_consent' => (bool) $row->owner_consent, 'expires_at' => $row->expires_at]);

        return ['user_id' => $ownerId, 'log_id' => (int) $row->id, 'expires_at' => (int) strtotime($row->expires_at.' UTC')];
    }

    public function end(int $logId, ?int $userId): void
    {
        $now = $this->now()->format('Y-m-d H:i:s');
        $updated = DB::connection('central')->table('impersonation_logs')->where('id', $logId)->whereNull('ended_at')->update(['ended_at' => $now]);
        if ($updated === 1) {
            $this->tenantAudit->record($userId, 'platform.impersonation.ended', 'allowed', 'tenant', $this->context->current()->id);
        }
    }

    private function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'));
    }
}
