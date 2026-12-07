<?php

declare(strict_types=1);

namespace App\Domain\Platform;

/** What each of our staff roles may do (docs/13 §১১). Anything not listed is denied. */
final class PlatformGate
{
    public const ROLES = ['owner', 'support', 'billing', 'devops'];

    private const MAP = [
        'owner' => ['tenants.view', 'tenants.manage', 'saas.manage', 'impersonate', 'platform.audit', 'staff.manage'],
        'support' => ['tenants.view', 'impersonate'],
        'billing' => ['tenants.view', 'saas.manage'],
        'devops' => ['tenants.view'],
    ];

    public static function allows(string $role, string $permission): bool
    {
        return in_array($permission, self::MAP[$role] ?? [], true);
    }

    /** @return list<string> everything this role may do; the menu shows only these */
    public static function permissionsFor(string $role): array
    {
        return self::MAP[$role] ?? [];
    }
}
