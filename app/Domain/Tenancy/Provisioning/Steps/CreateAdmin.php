<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Provisioning\Steps;

use App\Domain\Core\PhoneNumber;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\ProvisioningStep;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

final class CreateAdmin implements ProvisioningStep
{
    public function __construct(private readonly TenantContext $context) {}

    public function name(): string
    {
        return 'create_admin';
    }

    public function run(Tenant $tenant, ProvisioningInput $input): void
    {
        $this->context->run($tenant->toCurrent(), function () use ($input): void {
            $now = now()->utc();
            $db = DB::connection('tenant');
            $db->table('users')->insertOrIgnore([
                'name' => $input->adminName,
                'email' => $input->adminEmail,
                'phone' => $input->adminPhone === null ? null : PhoneNumber::normalize($input->adminPhone),
                'password' => $input->adminPasswordHash,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            // The first admin is the Owner, with all scope (docs/13 §৮: a tenant always has one).
            $userId = (int) $db->table('users')->where('email', $input->adminEmail)->value('id');
            $roleId = (int) $db->table('roles')->where('code', 'owner')->value('id');
            if ($userId > 0 && $roleId > 0) {
                $db->table('user_roles')->insertOrIgnore(['user_id' => $userId, 'role_id' => $roleId, 'created_at' => $now]);
                $db->table('user_scopes')->insertOrIgnore(['user_id' => $userId, 'role_id' => $roleId, 'scope_type' => 'all', 'scope_id' => 0]);
            }
        });
    }
}
