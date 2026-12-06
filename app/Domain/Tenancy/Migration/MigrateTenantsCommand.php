<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Migration;

use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Console\Command;

final class MigrateTenantsCommand extends Command
{
    protected $signature = 'tenants:migrate {--sync : Run in this process instead of queueing}';

    protected $description = 'Run pending tenant migrations for every live tenant';

    public function handle(TenantMigrator $migrator): int
    {
        $failed = 0;
        Tenant::query()->whereIn('status', ['trial', 'active', 'readonly', 'suspended'])->each(
            function (Tenant $tenant) use ($migrator, &$failed): void {
                if (! $this->option('sync')) {
                    MigrateTenantJob::dispatch($tenant->id);

                    return;
                }
                try {
                    $migrator->migrate($tenant);
                    $this->info("migrated {$tenant->slug}");
                } catch (\Throwable $e) {
                    $failed++;
                    $this->error("{$tenant->slug}: {$e->getMessage()}");
                }
            }
        );

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
