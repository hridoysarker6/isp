<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Bootstrappers;

use App\Domain\Tenancy\CurrentTenant;
use Illuminate\Log\Context\Repository as LogContext;

final class LogBootstrapper implements TenantBootstrapper
{
    public function __construct(private readonly LogContext $context) {}

    public function bootstrap(CurrentTenant $tenant): void
    {
        $this->context->add('tenant_uuid', $tenant->uuid);
    }

    public function reset(): void
    {
        $this->context->forget('tenant_uuid');
    }
}
