<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Migration;

use App\Domain\Tenancy\CentralJob;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/** One tenant per job, so a failure in one tenant never stops the others. */
final class MigrateTenantJob implements CentralJob, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $tenantId) {}

    public function handle(TenantMigrator $migrator): void
    {
        $lock = Cache::lock('migrate-tenant:'.$this->tenantId, 600);
        if (! $lock->get()) {
            return;
        }

        try {
            $migrator->migrate(Tenant::query()->findOrFail($this->tenantId));
        } finally {
            $lock->release();
        }
    }
}
