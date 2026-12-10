<?php

declare(strict_types=1);

namespace App\Domain\Platform;

use App\Domain\Saas\SaasSubscription;
use App\Domain\Tenancy\Models\Tenant;
use Psr\Clock\ClockInterface;

/**
 * Taking an ISP off the platform (docs/13 §১১): suspend is reversible and keeps every byte; terminate is the end of the account
 * and is only allowed from suspended, so it is always two deliberate steps. Neither touches the ISP's end-customer lines,
 * and the database is kept (it is deleted only by the retention process).
 *
 * Each change is one guarded UPDATE ("only if it is still in the state I checked"), so two admins clicking at once cannot both win.
 */
final class TenantLifecycle
{
    public function __construct(private readonly PlatformAudit $audit, private readonly ClockInterface $clock) {}

    public function suspend(int $platformUserId, int $tenantId, string $reason, ?string $ip = null): void
    {
        $reason = $this->reason($reason);
        $t = $this->tenant($tenantId);
        $done = in_array($t->status, ['trial', 'active', 'readonly'], true) && Tenant::query()->whereKey($tenantId)->where('status', $t->status)
            ->update(['status' => 'suspended', 'suspended_at' => $this->now(), 'suspended_reason' => $reason, 'suspended_by' => $platformUserId]) === 1;
        if (! $done) {
            throw new LifecycleException('Only a running ISP can be suspended.');
        }
        $this->audit->record($platformUserId, 'tenant.suspended', 'allowed', $tenantId, ['reason' => $reason], $ip);
    }

    /** Puts the ISP back to what its subscription says it should be, not to what it was before. */
    public function resume(int $platformUserId, int $tenantId, ?string $ip = null): string
    {
        $t = $this->tenant($tenantId);
        $status = match (SaasSubscription::query()->where('tenant_id', $tenantId)->value('status')) {
            'trialing' => 'trial',
            'readonly', 'canceled' => 'readonly',
            default => 'active',
        };
        $done = $t->status === 'suspended' && Tenant::query()->whereKey($tenantId)->where('status', 'suspended')
            ->update(['status' => $status, 'suspended_at' => null, 'suspended_reason' => null, 'suspended_by' => null]) === 1;
        if (! $done) {
            throw new LifecycleException('This ISP is not suspended.');
        }
        $this->audit->record($platformUserId, 'tenant.resumed', 'allowed', $tenantId, ['status' => $status], $ip);

        return $status;
    }

    /** The end of the account. The ISP's address stops answering; the data stays for the retention period. */
    public function terminate(int $platformUserId, int $tenantId, string $reason, string $typedSlug, ?string $ip = null): void
    {
        $reason = $this->reason($reason);
        $t = $this->tenant($tenantId);
        if ($t->status !== 'suspended') {
            throw new LifecycleException('Suspend the ISP first. Closing an account is a second, separate step.');
        }
        if (! hash_equals($t->slug, trim($typedSlug))) {
            throw new LifecycleException('Type the ISP\'s short name exactly to confirm.');
        }
        $done = Tenant::query()->whereKey($tenantId)->where('status', 'suspended')
            ->update(['status' => 'terminated', 'terminated_at' => $this->now(), 'terminated_reason' => $reason, 'terminated_by' => $platformUserId]) === 1;
        if (! $done) {
            throw new LifecycleException('This ISP changed while you were closing it. Look again.');
        }
        SaasSubscription::query()->where('tenant_id', $tenantId)->whereNot('status', 'canceled')->update(['status' => 'canceled', 'canceled_at' => $this->now()]);
        $this->audit->record($platformUserId, 'tenant.terminated', 'allowed', $tenantId, ['reason' => $reason], $ip);
    }

    private function tenant(int $tenantId): Tenant
    {
        return Tenant::query()->whereKey($tenantId)->first() ?? throw new LifecycleException('Unknown ISP.');
    }

    private function reason(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new LifecycleException('Write the reason.');
        }

        return mb_substr($reason, 0, 255);
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
