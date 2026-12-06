<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Backup;

use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Console\Command;

final class RestoreTenantCommand extends Command
{
    protected $signature = 'tenant:restore {slug} {manifest : path to the .manifest.json} {--force : skip the question}';

    protected $description = 'Replace an ISP database with a backup (destructive)';

    public function handle(TenantBackup $backup): int
    {
        $tenant = Tenant::query()->where('slug', (string) $this->argument('slug'))->firstOrFail();
        if (! $this->option('force') && ! $this->confirm("This REPLACES all data of {$tenant->slug} with the backup. Continue?")) {
            return self::FAILURE;
        }
        $backup->restore($tenant, (string) $this->argument('manifest'));
        $this->info("{$tenant->slug} restored.");

        return self::SUCCESS;
    }
}
