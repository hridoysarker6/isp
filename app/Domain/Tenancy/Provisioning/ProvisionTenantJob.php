<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Provisioning;

use App\Domain\Tenancy\CentralJob;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

final class ProvisionTenantJob implements CentralJob, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [5, 30];

    public function __construct(public readonly int $tenantId, public readonly ProvisioningInput $input) {}

    public function handle(TenantProvisioner $provisioner): void
    {
        $provisioner->provision(Tenant::query()->findOrFail($this->tenantId), $this->input);
    }
}
