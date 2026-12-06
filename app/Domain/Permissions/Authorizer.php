<?php

declare(strict_types=1);

namespace App\Domain\Permissions;

/** What services call to enforce a permission on every path (web, API, queue, console). Denials are audited. */
final class Authorizer
{
    public function __construct(
        private readonly PermissionResolver $resolver,
        private readonly AuditLogger $audit,
    ) {}

    public function ensure(int $userId, string $permission, ?Subject $subject = null, ?int $amount = null, bool $readOnly = false, string $via = 'web'): void
    {
        $decision = $this->resolver->check($userId, $permission, $subject, $amount, $readOnly);
        if ($decision->allowed()) {
            return;
        }
        $this->audit->record($userId, $permission, 'denied', via: $via, reason: $decision->outcome->value.':'.$decision->reason);

        throw new AccessDenied($permission, $decision);
    }
}
