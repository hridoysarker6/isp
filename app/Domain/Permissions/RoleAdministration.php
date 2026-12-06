<?php

declare(strict_types=1);

namespace App\Domain\Permissions;

use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;
use stdClass;

/** Role, scope and limit changes with the separation-of-duties rules of docs/13 §৮. Everything is audited. */
final class RoleAdministration
{
    public function __construct(
        private readonly PermissionResolver $resolver,
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
    ) {}

    /** @param list<array{type: string, id?: int}> $scopes */
    public function assignRole(int $actorId, int $targetUserId, string $roleCode, array $scopes): void
    {
        $this->authorizer->ensure($actorId, 'users.manage');
        if ($actorId === $targetUserId) {
            throw new PermissionException('Nobody grants roles to themselves.');
        }
        $role = $this->role($roleCode);
        $this->assertCanGrantRank($actorId, (int) $role->rank);
        if ($scopes === []) {
            throw new PermissionException('A role needs at least one scope (use type "all" for everything).');
        }

        DB::connection('tenant')->transaction(function () use ($actorId, $targetUserId, $role, $roleCode, $scopes): void {
            $db = DB::connection('tenant');
            $db->table('user_roles')->insertOrIgnore(['user_id' => $targetUserId, 'role_id' => $role->id, 'created_at' => $this->now()]);
            foreach ($scopes as $scope) {
                if (! in_array($scope['type'], ['all', 'branch', 'zone', 'pop', 'reseller', 'own', 'assigned'], true)) {
                    throw new PermissionException("Unknown scope type {$scope['type']}.");
                }
                $db->table('user_scopes')->insertOrIgnore([
                    'user_id' => $targetUserId, 'role_id' => $role->id, 'scope_type' => $scope['type'], 'scope_id' => $scope['id'] ?? 0,
                ]);
            }
            $this->audit->record($actorId, 'role.assigned', 'allowed', 'user', $targetUserId, meta: ['role' => $roleCode, 'scopes' => $scopes]);
        });
        $this->resolver->forgetUser($targetUserId);
    }

    public function revokeRole(int $actorId, int $targetUserId, string $roleCode): void
    {
        $this->authorizer->ensure($actorId, 'users.manage');
        $role = $this->role($roleCode);
        $this->assertCanGrantRank($actorId, (int) $role->rank);

        DB::connection('tenant')->transaction(function () use ($actorId, $targetUserId, $role, $roleCode): void {
            $db = DB::connection('tenant');
            if ($roleCode === 'owner') {
                $owners = $db->table('user_roles')->where('role_id', $role->id)->lockForUpdate()->pluck('user_id')->map(fn ($v): int => (int) $v)->all();
                if (in_array($targetUserId, $owners, true) && count($owners) < 2) {
                    throw new PermissionException('The last owner cannot be removed.');
                }
            }
            $db->table('user_scopes')->where('user_id', $targetUserId)->where('role_id', $role->id)->delete();
            $db->table('user_roles')->where('user_id', $targetUserId)->where('role_id', $role->id)->delete();
            $this->audit->record($actorId, 'role.revoked', 'allowed', 'user', $targetUserId, meta: ['role' => $roleCode]);
        });
        $this->resolver->forgetUser($targetUserId);
    }

    /** Copies a role (usually a system template) into an editable custom role. */
    public function cloneRole(int $actorId, string $fromCode, string $newCode, string $newName): void
    {
        $this->authorizer->ensure($actorId, 'roles.manage');
        $from = $this->role($fromCode);
        $this->assertCanGrantRank($actorId, (int) $from->rank);

        DB::connection('tenant')->transaction(function () use ($actorId, $from, $fromCode, $newCode, $newName): void {
            $db = DB::connection('tenant');
            if ($db->table('roles')->where('code', $newCode)->exists()) {
                throw new PermissionException("Role {$newCode} already exists.");
            }
            $now = $this->now();
            $id = (int) $db->table('roles')->insertGetId([
                'code' => $newCode, 'name' => $newName, 'is_system' => false, 'rank' => $from->rank,
                'parent_template' => $fromCode, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $db->statement('INSERT INTO role_permissions (role_id, permission, grade) SELECT ?, permission, grade FROM role_permissions WHERE role_id = ?', [$id, $from->id]);
            $db->statement('INSERT INTO role_limits (role_id, `key`, value, unit) SELECT ?, `key`, value, unit FROM role_limits WHERE role_id = ?', [$id, $from->id]);
            $this->audit->record($actorId, 'role.cloned', 'allowed', 'role', $id, meta: ['from' => $fromCode, 'code' => $newCode]);
        });
    }

    public function grantPermission(int $actorId, string $roleCode, string $permission, Grade $grade): void
    {
        $this->authorizer->ensure($actorId, 'roles.manage');
        $role = $this->customRole($roleCode);
        $this->assertNotOwnRole($actorId, (int) $role->id);
        if (! PermissionMatrix::exists($permission)) {
            throw new PermissionException("Unknown permission {$permission}.");
        }
        // nobody hands out what they do not hold themselves
        if ($this->resolver->check($actorId, $permission, readOnly: true)->outcome === Outcome::Deny) {
            throw new PermissionException('You cannot grant a permission you do not hold.');
        }

        DB::connection('tenant')->transaction(function () use ($actorId, $role, $permission, $grade): void {
            DB::connection('tenant')->table('role_permissions')->upsert(
                [['role_id' => $role->id, 'permission' => $permission, 'grade' => $grade->value]], ['role_id', 'permission'], ['grade'],
            );
            $this->audit->record($actorId, 'role.permission_granted', 'allowed', 'role', (int) $role->id, meta: ['permission' => $permission, 'grade' => $grade->value]);
        });
        $this->resolver->forgetRole((int) $role->id);
    }

    public function revokePermission(int $actorId, string $roleCode, string $permission): void
    {
        $this->authorizer->ensure($actorId, 'roles.manage');
        $role = $this->customRole($roleCode);

        DB::connection('tenant')->transaction(function () use ($actorId, $role, $permission): void {
            DB::connection('tenant')->table('role_permissions')->where('role_id', $role->id)->where('permission', $permission)->delete();
            $this->audit->record($actorId, 'role.permission_revoked', 'allowed', 'role', (int) $role->id, meta: ['permission' => $permission]);
        });
        $this->resolver->forgetRole((int) $role->id);
    }

    public function setLimit(int $actorId, string $roleCode, string $key, int $value): void
    {
        $this->authorizer->ensure($actorId, 'roles.manage');
        if ($value < 0) {
            throw new PermissionException('A limit cannot be negative.');
        }
        $role = $this->role($roleCode);
        $current = DB::connection('tenant')->table('role_limits')->where('role_id', $role->id)->where('key', $key)->value('value');
        if ($value > (int) ($current ?? 0)) {
            $this->assertNotOwnRole($actorId, (int) $role->id);
        }

        DB::connection('tenant')->transaction(function () use ($actorId, $role, $key, $value, $current): void {
            DB::connection('tenant')->table('role_limits')->upsert(
                [['role_id' => $role->id, 'key' => $key, 'value' => $value, 'unit' => str_ends_with($key, '_minor') ? 'minor' : 'count']],
                ['role_id', 'key'], ['value', 'unit'],
            );
            $this->audit->record($actorId, 'role.limit_changed', 'allowed', 'role', (int) $role->id, meta: ['key' => $key, 'from' => $current, 'to' => $value]);
        });
        $this->resolver->forgetRole((int) $role->id);
    }

    private function assertCanGrantRank(int $actorId, int $roleRank): void
    {
        $actorRank = $this->resolver->maxRank($actorId);
        if ($actorRank < 100 && $roleRank >= $actorRank) {
            throw new PermissionException('You can only manage roles below your own level.');
        }
    }

    private function assertNotOwnRole(int $actorId, int $roleId): void
    {
        $has = DB::connection('tenant')->table('user_roles')->where('user_id', $actorId)->where('role_id', $roleId)->exists();
        if ($has) {
            throw new PermissionException('You cannot raise the rights of a role you hold yourself.');
        }
    }

    private function role(string $code): stdClass
    {
        return DB::connection('tenant')->table('roles')->where('code', $code)->first()
            ?? throw new PermissionException("Unknown role {$code}.");
    }

    private function customRole(string $code): stdClass
    {
        $role = $this->role($code);
        if ((bool) $role->is_system) {
            throw new PermissionException('System roles are templates; clone one first.');
        }

        return $role;
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
