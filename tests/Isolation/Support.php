<?php

declare(strict_types=1);

namespace Tests\Isolation;

use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantDomain;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Helpers that create two real tenant databases for isolation tests. */
final class Support
{
    public static function makeTenant(string $slug): Tenant
    {
        $db = 'isp_test_'.$slug;
        DB::connection('central')->statement("CREATE DATABASE IF NOT EXISTS `{$db}` CHARACTER SET utf8mb4");
        DB::connection('central')->statement("DROP TABLE IF EXISTS `{$db}`.`notes`");
        DB::connection('central')->statement("CREATE TABLE `{$db}`.`notes` (id INT AUTO_INCREMENT PRIMARY KEY, body VARCHAR(100))");

        $tenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => strtoupper($slug),
            'slug' => $slug,
            'status' => 'active',
            'db_host' => config('database.connections.central.host'),
            'db_port' => (int) config('database.connections.central.port'),
            'db_name' => $db,
            'db_user' => config('database.connections.central.username'),
            'db_password' => (string) config('database.connections.central.password'),
            'operating_mode' => 'live',
        ]);
        TenantDomain::query()->create(['tenant_id' => $tenant->id, 'domain' => $slug.'.isp.test', 'is_primary' => true]);

        return $tenant;
    }
}
