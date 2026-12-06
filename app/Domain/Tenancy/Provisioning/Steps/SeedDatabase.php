<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Provisioning\Steps;

use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\ProvisioningStep;
use App\Domain\Tenancy\TenantContext;
use Database\Seeders\Tenant\TenantDatabaseSeeder;

final class SeedDatabase implements ProvisioningStep
{
    public function __construct(private readonly TenantContext $context) {}

    public function name(): string
    {
        return 'seed';
    }

    public function run(Tenant $tenant, ProvisioningInput $input): void
    {
        $this->context->run($tenant->toCurrent(), function (): void {
            app(TenantDatabaseSeeder::class)->setContainer(app())->__invoke();
        });
    }
}
