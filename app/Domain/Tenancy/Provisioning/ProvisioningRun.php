<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Provisioning;

use App\Domain\Tenancy\Models\CentralModel;

class ProvisioningRun extends CentralModel
{
    protected $table = 'tenant_provisioning_runs';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'finished_at' => 'datetime'];
    }
}
