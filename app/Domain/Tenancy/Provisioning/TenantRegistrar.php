<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Provisioning;

use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantDomain;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Creates the central tenant record and queues provisioning. */
final class TenantRegistrar
{
    public function register(string $name, string $slug, ProvisioningInput $input): Tenant
    {
        $tenant = DB::connection('central')->transaction(function () use ($name, $slug): Tenant {
            $uuid = (string) Str::uuid();
            $tenant = Tenant::query()->create([
                'uuid' => $uuid,
                'name' => $name,
                'slug' => $slug,
                'status' => 'provisioning',
                'db_host' => (string) config('database.connections.central.host'),
                'db_port' => (int) config('database.connections.central.port'),
                'db_name' => mb_substr('isp_t_'.str_replace('-', '_', $slug), 0, 64),
                'db_user' => 'u_'.substr(md5($uuid), 0, 14),
                'db_password' => Str::random(32),
                'operating_mode' => 'shadow',
            ]);
            TenantDomain::query()->create([
                'tenant_id' => $tenant->id,
                'domain' => $slug.'.'.config('tenancy.base_domain'),
                'is_primary' => true,
            ]);

            return $tenant;
        });

        ProvisionTenantJob::dispatch($tenant->id, $input);

        return $tenant;
    }
}
