<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Bootstrappers;

use App\Domain\Tenancy\CurrentTenant;

interface TenantBootstrapper
{
    public function bootstrap(CurrentTenant $tenant): void;

    /** Must undo everything bootstrap() did. */
    public function reset(): void;
}
