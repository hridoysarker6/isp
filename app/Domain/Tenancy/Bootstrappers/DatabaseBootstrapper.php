<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Bootstrappers;

use App\Domain\Tenancy\CurrentTenant;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\DatabaseManager;

final class DatabaseBootstrapper implements TenantBootstrapper
{
    public function __construct(private readonly Config $config, private readonly DatabaseManager $db) {}

    public function bootstrap(CurrentTenant $tenant): void
    {
        $this->db->purge('tenant');
        $this->config->set('database.connections.tenant.host', $tenant->dbHost);
        $this->config->set('database.connections.tenant.port', (string) $tenant->dbPort);
        $this->config->set('database.connections.tenant.database', $tenant->dbName);
        $this->config->set('database.connections.tenant.username', $tenant->dbUser);
        $this->config->set('database.connections.tenant.password', $tenant->dbPassword);
    }

    public function reset(): void
    {
        $this->db->purge('tenant');
        foreach (['host', 'database', 'username', 'password'] as $key) {
            $this->config->set('database.connections.tenant.'.$key, null);
        }
    }
}
