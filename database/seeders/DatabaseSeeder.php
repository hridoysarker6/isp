<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Only what a live system needs, and nothing that is fake: it is safe to run in production.
 * Tenant roles, ledger accounts and settings are created when an ISP is provisioned, the first platform
 * owner with `php artisan platform:create-user`. Demo data (fake ISPs, password "password") is NOT here:
 * it lives in DemoSeeder, started only by `php artisan demo:seed`, and refuses to run outside local/testing.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(SaasPlanSeeder::class);
    }
}
