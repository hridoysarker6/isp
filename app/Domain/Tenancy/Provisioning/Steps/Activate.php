<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Provisioning\Steps;

use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\ProvisioningStep;

final class Activate implements ProvisioningStep
{
    public function name(): string
    {
        return 'activate';
    }

    public function run(Tenant $tenant, ProvisioningInput $input): void
    {
        if ($tenant->status === 'provisioning') {
            $tenant->forceFill(['status' => 'active', 'activated_at' => now()->utc()])->save();
        }
    }
}
