<?php

declare(strict_types=1);

namespace App\Domain\Operations;

use App\Domain\Tenancy\Backup\BackupTenantCommand;
use App\Domain\Tenancy\Backup\RestoreTenantCommand;
use Illuminate\Support\ServiceProvider;

final class OperationsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->commands([RunTenantTaskCommand::class, BackupTenantCommand::class, RestoreTenantCommand::class, LiveCheckCommand::class]);
    }
}
