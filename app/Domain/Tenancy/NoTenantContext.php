<?php

declare(strict_types=1);

namespace App\Domain\Tenancy;

use RuntimeException;

final class NoTenantContext extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('No tenant context is set. Tenant data cannot be accessed from central code.');
    }
}
