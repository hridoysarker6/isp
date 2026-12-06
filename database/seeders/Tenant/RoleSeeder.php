<?php

declare(strict_types=1);

namespace Database\Seeders\Tenant;

use App\Domain\Permissions\PermissionSync;
use Illuminate\Database\Seeder;

final class RoleSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionSync::class)->sync();
    }
}
