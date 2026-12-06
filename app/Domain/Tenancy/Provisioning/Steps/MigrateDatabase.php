<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Provisioning\Steps;

use App\Domain\Tenancy\Migration\TenantMigrator;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\ProvisioningStep;

final class MigrateDatabase implements ProvisioningStep
{
    public function __construct(private readonly TenantMigrator $migrator) {}

    public function name(): string
    {
        return 'migrate';
    }

    public function run(Tenant $tenant, ProvisioningInput $input): void
    {
        $this->migrator->migrate($tenant);
    }
}
