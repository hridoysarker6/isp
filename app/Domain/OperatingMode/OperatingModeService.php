<?php

declare(strict_types=1);

namespace App\Domain\OperatingMode;

use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;

/** Switches an ISP between shadow (nothing leaves) and live. Going live is a deliberate, audited, step-up action. */
final class OperatingModeService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
    ) {}

    public function set(int $actorId, string $mode): void
    {
        if (! in_array($mode, ['shadow', 'live'], true)) {
            throw new \InvalidArgumentException("Unknown operating mode {$mode}.");
        }
        $this->authorizer->ensure($actorId, 'settings.security');

        $current = $this->context->current();
        $this->context->runCentral(fn () => Tenant::query()->whereKey($current->id)->update(['operating_mode' => $mode]));
        // The snapshot held by the context is immutable; rebuild it so this request sees the change.
        $fresh = Tenant::query()->findOrFail($current->id)->toCurrent();
        $this->context->switchTo(null);
        $this->context->switchTo($fresh);

        $this->audit->record($actorId, 'operating_mode.changed', 'allowed', 'tenant', $current->id, meta: ['from' => $current->operatingMode, 'to' => $mode]);
    }
}
