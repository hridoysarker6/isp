<?php

declare(strict_types=1);

namespace App\Domain\Permissions;

use Illuminate\Support\Facades\DB;

/** Read side of role management: what each role may do, for the roles page. Needs `roles.manage` (view). */
final class RoleCatalog
{
    public function __construct(private readonly Authorizer $authorizer) {}

    /** @return array<int, array{code: string, name: string, is_system: bool, rank: int, parent: string|null, users: int, permissions: int}> */
    public function list(int $actorId): array
    {
        $this->authorizer->ensure($actorId, 'roles.manage', readOnly: true);
        $db = DB::connection('tenant');
        $users = $db->table('user_roles')->selectRaw('role_id, COUNT(*) as c')->groupBy('role_id')->pluck('c', 'role_id');
        $perms = $db->table('role_permissions')->selectRaw('role_id, COUNT(*) as c')->groupBy('role_id')->pluck('c', 'role_id');

        return $db->table('roles')->orderByDesc('rank')->orderBy('name')->get()->map(fn ($r): array => [
            'code' => (string) $r->code, 'name' => (string) $r->name, 'is_system' => (bool) $r->is_system, 'rank' => (int) $r->rank,
            'parent' => $r->parent_template === null ? null : (string) $r->parent_template,
            'users' => (int) ($users[$r->id] ?? 0), 'permissions' => (int) ($perms[$r->id] ?? 0),
        ])->values()->all();
    }

    /**
     * Every permission in the matrix with this role's grade (null = none), grouped by module, plus its limits.
     *
     * @return array{code: string, name: string, is_system: bool, modules: array<int, array{module: string, items: array<int, array{permission: string, grade: string|null, step_up: bool}>}>, limits: array<int, array{key: string, value: int, unit: string}>}|null
     */
    public function show(int $actorId, string $code): ?array
    {
        $this->authorizer->ensure($actorId, 'roles.manage', readOnly: true);
        $db = DB::connection('tenant');
        $role = $db->table('roles')->where('code', $code)->first();
        if ($role === null) {
            return null;
        }
        /** @var array<string, string> $grades */
        $grades = $db->table('role_permissions')->where('role_id', $role->id)->pluck('grade', 'permission')->all();
        $modules = [];
        foreach (PermissionMatrix::permissions() as $p) {
            $modules[PermissionMatrix::module($p)][] = ['permission' => $p, 'grade' => $grades[$p] ?? null, 'step_up' => PermissionMatrix::requiresStepUp($p)];
        }
        $out = [];
        foreach ($modules as $m => $items) {
            $out[] = ['module' => (string) $m, 'items' => $items];
        }

        $set = $db->table('role_limits')->where('role_id', $role->id)->pluck('value', 'key');
        $limits = [];
        foreach (PermissionMatrix::ENFORCED_LIMITS as $permission => $key) {
            if (($grades[$permission] ?? null) === Grade::Limited->value) {
                $limits[] = ['key' => $key, 'value' => (int) ($set[$key] ?? 0), 'unit' => str_ends_with($key, '_minor') ? 'minor' : 'count'];
            }
        }

        return [
            'code' => (string) $role->code, 'name' => (string) $role->name, 'is_system' => (bool) $role->is_system, 'modules' => $out,
            'limits' => $limits,
        ];
    }
}
