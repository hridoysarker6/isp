<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Backup;

use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Console\Command;

final class BackupTenantCommand extends Command
{
    protected $signature = 'tenant:backup {slug? : one ISP; leave out for all live ISPs} {--dir= : where to put the files}';

    protected $description = 'Back up an ISP database together with its wrapped data keys';

    public function handle(TenantBackup $backup): int
    {
        $dir = (string) ($this->option('dir') ?: storage_path('app/backups'));
        $query = Tenant::query()->whereIn('status', ['trial', 'active', 'readonly', 'suspended']);
        if ($this->argument('slug') !== null) {
            $query->where('slug', (string) $this->argument('slug'));
        }

        $failed = 0;
        foreach ($query->get() as $tenant) {
            try {
                $r = $backup->backup($tenant, $dir.DIRECTORY_SEPARATOR.$tenant->slug);
                $this->info("{$tenant->slug}: {$r['manifest']}");
            } catch (\Throwable $e) {
                $failed++;
                $this->error("{$tenant->slug}: {$e->getMessage()}");
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
