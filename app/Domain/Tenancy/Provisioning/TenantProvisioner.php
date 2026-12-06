<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Provisioning;

use App\Domain\Tenancy\Models\Tenant;
use Throwable;

/** Runs the provisioning steps in order; finished steps are skipped on retry. */
final class TenantProvisioner
{
    /** @param  list<ProvisioningStep>  $steps */
    public function __construct(private readonly array $steps) {}

    public function provision(Tenant $tenant, ProvisioningInput $input): void
    {
        foreach ($this->steps as $step) {
            $run = ProvisioningRun::query()->firstOrCreate(
                ['tenant_id' => $tenant->id, 'step' => $step->name()],
                ['status' => 'pending'],
            );
            if ($run->status === 'done') {
                continue;
            }

            $run->forceFill(['status' => 'running', 'error' => null, 'started_at' => now()->utc()])->save();

            try {
                $step->run($tenant, $input);
            } catch (Throwable $e) {
                $run->forceFill(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 1000), 'finished_at' => now()->utc()])->save();

                throw $e;
            }

            $run->forceFill(['status' => 'done', 'finished_at' => now()->utc()])->save();
        }
    }
}
