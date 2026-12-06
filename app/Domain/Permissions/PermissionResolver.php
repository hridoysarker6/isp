<?php

declare(strict_types=1);

namespace App\Domain\Permissions;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Deny by default. Order (docs/13 §২.২): permission -> scope -> limit -> step-up.
 * Feature flags and the SaaS read-only gate plug in before this once those modules exist.
 */
final class PermissionResolver
{
    public function __construct(private readonly StepUp $stepUp) {}

    public function check(int $userId, string $permission, ?Subject $subject = null, ?int $amount = null, bool $readOnly = false): Decision
    {
        if (! PermissionMatrix::exists($permission)) {
            throw new PermissionException("Unknown permission {$permission}.");
        }

        $profile = $this->profile($userId);
        $candidates = [];
        foreach ($profile['roles'] as $roleId) {
            $grade = $profile['grants'][$roleId][$permission] ?? null;
            if ($grade === null) {
                continue;
            }
            $g = Grade::from($grade);
            if ($g === Grade::View && ! $readOnly && ! PermissionMatrix::isRead($permission)) {
                continue;
            }
            $candidates[$roleId] = $g;
        }
        if ($candidates === []) {
            return Decision::deny('no_permission');
        }

        if ($subject !== null) {
            $candidates = array_filter($candidates, fn (Grade $g, int $roleId): bool => $this->inScope($userId, $profile['scopes'][$roleId] ?? [], $subject), ARRAY_FILTER_USE_BOTH);
            if ($candidates === []) {
                return Decision::deny('out_of_scope');
            }
        }

        if (! in_array(Grade::Full, $candidates, true)) {
            $key = PermissionMatrix::limitKey($permission);
            if ($key !== null && $amount !== null) {
                $limit = 0;
                foreach ($candidates as $roleId => $g) {
                    if ($g === Grade::Limited) {
                        $limit = max($limit, $profile['limits'][$roleId][$key] ?? 0);
                    }
                }
                if ($amount > $limit) {
                    return new Decision(Outcome::NeedsApproval, 'over_limit');
                }
            }
        }

        // Looking is not the sensitive part; step-up guards the change itself.
        if (! $readOnly && PermissionMatrix::requiresStepUp($permission) && ! $this->stepUp->isFresh($userId)) {
            return new Decision(Outcome::NeedsStepUp, 'step_up_required');
        }

        return Decision::allow();
    }

    public function forgetUser(int $userId): void
    {
        Cache::forget($this->cacheKey($userId));
    }

    public function forgetRole(int $roleId): void
    {
        foreach (DB::connection('tenant')->table('user_roles')->where('role_id', $roleId)->pluck('user_id') as $userId) {
            $this->forgetUser((int) $userId);
        }
    }

    /** Highest role rank the user holds (0 if none). */
    public function maxRank(int $userId): int
    {
        return $this->profile($userId)['max_rank'];
    }

    /**
     * Scopes of every role of the user that grants this permission (for list filtering).
     *
     * @return list<array{type: string, id: int}>
     */
    public function scopesFor(int $userId, string $permission): array
    {
        $profile = $this->profile($userId);
        $out = [];
        foreach ($profile['roles'] as $roleId) {
            $grade = $profile['grants'][$roleId][$permission] ?? null;
            if ($grade === null || (Grade::from($grade) === Grade::View && ! PermissionMatrix::isRead($permission))) {
                continue;
            }
            foreach ($profile['scopes'][$roleId] ?? [] as $scope) {
                $out[] = $scope;
            }
        }

        return $out;
    }

    /** @return list<string> */
    public function roleCodes(int $userId): array
    {
        return $this->profile($userId)['codes'];
    }

    /**
     * @param  list<array{type: string, id: int}>  $scopes
     */
    private function inScope(int $userId, array $scopes, Subject $s): bool
    {
        foreach ($scopes as $scope) {
            $ok = match ($scope['type']) {
                'all' => true,
                'branch' => $s->branchId === $scope['id'],
                'zone' => $s->zoneId === $scope['id'],
                'pop' => $s->popId === $scope['id'],
                'reseller' => in_array($scope['id'], $s->resellerPath, true),
                'own' => $s->createdBy === $userId,
                'assigned' => $s->assignedTo === $userId,
                default => false,
            };
            if ($ok) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{roles: list<int>, codes: list<string>, max_rank: int, grants: array<int, array<string, string>>, scopes: array<int, list<array{type: string, id: int}>>, limits: array<int, array<string, int>>}
     */
    private function profile(int $userId): array
    {
        /** @var array{roles: list<int>, codes: list<string>, max_rank: int, grants: array<int, array<string, string>>, scopes: array<int, list<array{type: string, id: int}>>, limits: array<int, array<string, int>>} */
        return Cache::remember($this->cacheKey($userId), 3600, fn (): array => $this->load($userId));
    }

    /** @return array<string, mixed> */
    private function load(int $userId): array
    {
        $db = DB::connection('tenant');
        $roles = $db->table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('user_roles.user_id', $userId)->get(['roles.id', 'roles.code', 'roles.rank']);
        $ids = $roles->pluck('id')->map(fn ($v): int => (int) $v)->all();

        $grants = [];
        foreach ($db->table('role_permissions')->whereIn('role_id', $ids)->get() as $row) {
            $grants[(int) $row->role_id][(string) $row->permission] = (string) $row->grade;
        }
        $limits = [];
        foreach ($db->table('role_limits')->whereIn('role_id', $ids)->get() as $row) {
            $limits[(int) $row->role_id][(string) $row->key] = (int) $row->value;
        }
        $scopes = [];
        foreach ($db->table('user_scopes')->where('user_id', $userId)->get() as $row) {
            $scopes[(int) $row->role_id][] = ['type' => (string) $row->scope_type, 'id' => (int) $row->scope_id];
        }

        return [
            'roles' => $ids,
            'codes' => $roles->pluck('code')->map(fn ($v): string => (string) $v)->all(),
            'max_rank' => (int) $roles->max('rank'),
            'grants' => $grants,
            'scopes' => $scopes,
            'limits' => $limits,
        ];
    }

    private function cacheKey(int $userId): string
    {
        return "perm.user.{$userId}";
    }
}
