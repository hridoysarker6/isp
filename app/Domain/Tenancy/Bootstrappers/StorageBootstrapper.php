<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Bootstrappers;

use App\Domain\Tenancy\CurrentTenant;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Filesystem\FilesystemManager;

final class StorageBootstrapper implements TenantBootstrapper
{
    public function __construct(private readonly Config $config, private readonly FilesystemManager $storage) {}

    public function bootstrap(CurrentTenant $tenant): void
    {
        $this->config->set('filesystems.disks.tenant.root', storage_path('app/tenants/'.$tenant->uuid));
        $this->storage->forgetDisk('tenant');
    }

    public function reset(): void
    {
        $this->config->set('filesystems.disks.tenant.root', storage_path('app/tenants/_none'));
        $this->storage->forgetDisk('tenant');
    }
}
