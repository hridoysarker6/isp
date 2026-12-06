<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Provisioning\Steps;

use App\Domain\Encryption\DataKeyService;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\ProvisioningStep;

final class CreateDataKey implements ProvisioningStep
{
    public function __construct(private readonly DataKeyService $keys) {}

    public function name(): string
    {
        return 'create_data_key';
    }

    public function run(Tenant $tenant, ProvisioningInput $input): void
    {
        $this->keys->provision($tenant);
    }
}
