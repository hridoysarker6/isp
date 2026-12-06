<?php

declare(strict_types=1);

namespace Database\Seeders\Tenant;

use Illuminate\Database\Seeder;

/** Seeds a fresh tenant DB (roles, accounts, settings...). Grows with the modules. */
final class TenantDatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(RoleSeeder::class);
        $this->call(LedgerAccountSeeder::class);
    }
}
