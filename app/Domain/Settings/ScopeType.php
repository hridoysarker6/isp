<?php

declare(strict_types=1);

namespace App\Domain\Settings;

/** Most specific first (docs/09 §1). Router, role and user are side scopes, used only by settings that declare them. */
enum ScopeType: string
{
    case User = 'user';
    case Role = 'role';
    case Router = 'router';
    case Connection = 'connection';
    case Customer = 'customer';
    case Package = 'package';
    case Reseller = 'reseller';
    case Pop = 'pop';
    case Zone = 'zone';
    case Branch = 'branch';
    case Tenant = 'tenant';

    /** Tenant-wide values use scope_id 0. */
    public const TENANT_ID = 0;
}
