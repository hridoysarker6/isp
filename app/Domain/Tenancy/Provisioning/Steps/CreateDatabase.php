<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Provisioning\Steps;

use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\ProvisioningStep;
use Illuminate\Support\Facades\DB;

/** Creates the tenant DB and a DB user that can reach only that DB. */
final class CreateDatabase implements ProvisioningStep
{
    public function name(): string
    {
        return 'create_database';
    }

    public function run(Tenant $tenant, ProvisioningInput $input): void
    {
        $db = DB::connection('central');
        $host = (string) config('tenancy.db_user_host', '%');
        $pdo = $db->getPdo();
        $schema = $this->ident($tenant->db_name);
        $user = $pdo->quote($tenant->db_user).'@'.$pdo->quote($host);

        $db->statement("CREATE DATABASE IF NOT EXISTS {$schema} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $db->statement("CREATE USER IF NOT EXISTS {$user} IDENTIFIED BY ".$pdo->quote($tenant->db_password));
        $db->statement("ALTER USER {$user} IDENTIFIED BY ".$pdo->quote($tenant->db_password));
        // "_" and "%" are wildcards in GRANT database names; escape so the grant matches this DB only.
        $grantSchema = '`'.str_replace(['\\', '_', '%', '`'], ['\\\\', '\\_', '\\%', '``'], $tenant->db_name).'`';
        $db->statement("GRANT ALL PRIVILEGES ON {$grantSchema}.* TO {$user}");
    }

    private function ident(string $name): string
    {
        return '`'.str_replace('`', '``', $name).'`';
    }
}
