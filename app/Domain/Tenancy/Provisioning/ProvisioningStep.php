<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Provisioning;

use App\Domain\Tenancy\Models\Tenant;

interface ProvisioningStep
{
    /** Stable key stored in tenant_provisioning_runs. */
    public function name(): string;

    /** Must be safe to run again after a partial failure. */
    public function run(Tenant $tenant, ProvisioningInput $input): void;
}
