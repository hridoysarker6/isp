<?php

declare(strict_types=1);

namespace App\Domain\Auth;

use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use App\Domain\Permissions\PermissionResolver;
use App\Domain\Permissions\RoleAdministration;
use App\Domain\Saas\Entitlements;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Psr\Clock\ClockInterface;

/** Staff accounts of one ISP: create, disable, reset password. Every call checks `users.manage` and is audited. */
final class UserAdministration
{
    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly PermissionResolver $resolver,
        private readonly RoleAdministration $roles,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
        private readonly Entitlements $entitlements,
        private readonly LoginIdentifier $identifiers,
    ) {}

    /** @return array<string, mixed> */
    public function create(int $actorId, string $name, ?string $email, string $roleCode, string $temporaryPassword, ?string $phone = null): array
    {
        $this->authorizer->ensure($actorId, 'users.manage');
        ['phone' => $phone, 'email' => $email] = $this->identifiers->check($phone, $email);
        $this->entitlements->ensureRoom('staff', TenantUser::query()->where('status', 'active')->count());

        return DB::connection('tenant')->transaction(function () use ($actorId, $name, $email, $phone, $roleCode, $temporaryPassword): array {
            $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $id = (int) DB::connection('tenant')->table('users')->insertGetId([
                'name' => $name, 'email' => $email, 'phone' => $phone, 'password' => Hash::make($temporaryPassword),
                'status' => 'active', 'must_change_password' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->roles->assignRole($actorId, $id, $roleCode, [['type' => 'all']]);
            $this->audit->record($actorId, 'user.created', 'allowed', 'user', $id, via: 'web', meta: ['role' => $roleCode]);

            return ['id' => $id, 'email' => $email, 'phone' => $phone];
        });
    }

    /** The number a colleague signs in with; also how older accounts get one. */
    public function setPhone(int $actorId, int $targetId, string $phone): void
    {
        $this->authorizer->ensure($actorId, 'users.manage');
        if ($actorId !== $targetId) {
            $this->assertCanManage($actorId, $targetId);
        }
        $user = TenantUser::query()->find($targetId) ?? throw new PermissionException('Unknown user.');
        $clean = $this->identifiers->check($phone, $user->email, $targetId)['phone'] ?? throw new PermissionException('A mobile number is needed to sign in.');
        DB::connection('tenant')->table('users')->where('id', $targetId)->update(['phone' => $clean]);
        $this->audit->record($actorId, 'user.phone_changed', 'allowed', 'user', $targetId, via: 'web');
    }

    public function setStatus(int $actorId, int $targetId, bool $active): void
    {
        $this->authorizer->ensure($actorId, 'users.manage');
        if ($actorId === $targetId) {
            throw new PermissionException('You cannot disable your own account.');
        }
        $this->assertCanManage($actorId, $targetId);
        if (! $active && in_array('owner', $this->resolver->roleCodes($targetId), true) && $this->activeOwners() < 2) {
            throw new PermissionException('The last owner cannot be disabled.');
        }

        DB::connection('tenant')->table('users')->where('id', $targetId)->update(['status' => $active ? 'active' : 'disabled']);
        if (! $active) {
            // a disabled user's open sessions die on their next request (EnsureSessionIsValid)
            DB::connection('tenant')->table('users')->where('id', $targetId)->update(['remember_token' => null]);
        }
        $this->resolver->forgetUser($targetId);
        $this->audit->record($actorId, $active ? 'user.enabled' : 'user.disabled', 'allowed', 'user', $targetId, via: 'web');
    }

    public function resetPassword(int $actorId, int $targetId, string $temporaryPassword): void
    {
        $this->authorizer->ensure($actorId, 'users.manage');
        if ($actorId === $targetId) {
            throw new PermissionException('Use the password page for your own account.');
        }
        $this->assertCanManage($actorId, $targetId);

        DB::connection('tenant')->table('users')->where('id', $targetId)->update([
            'password' => Hash::make($temporaryPassword), 'must_change_password' => true, 'remember_token' => null,
        ]);
        $this->audit->record($actorId, 'user.password_reset', 'allowed', 'user', $targetId, via: 'web');
    }

    /** @return array<int, array<string, mixed>> */
    public function list(int $actorId): array
    {
        $this->authorizer->ensure($actorId, 'users.manage', readOnly: true);
        $db = DB::connection('tenant');
        $roles = $db->table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->select('user_roles.user_id', 'user_roles.role_id', 'roles.code', 'roles.name')->get()->groupBy('user_id');
        $names = [
            'branch' => $db->table('branches')->pluck('name', 'id')->all(),
            'zone' => $db->table('zones')->pluck('name', 'id')->all(),
            'pop' => $db->table('pops')->pluck('name', 'id')->all(),
        ];
        $scopes = $db->table('user_scopes')->get()->groupBy(fn ($s): string => $s->user_id.':'.$s->role_id);

        return $db->table('users')->orderBy('name')->get()->map(fn ($u): array => [
            'id' => (int) $u->id, 'name' => $u->name, 'email' => $u->email, 'phone' => $u->phone, 'status' => $u->status,
            'last_login_at' => $u->last_login_at,
            'roles' => ($roles[$u->id] ?? collect())->map(fn ($r): array => [
                'code' => $r->code, 'name' => $r->name,
                'scopes' => ($scopes[$u->id.':'.$r->role_id] ?? collect())->map(fn ($s): string => $s->scope_type === 'all' || $s->scope_id === 0
                    ? (string) $s->scope_type
                    : $s->scope_type.': '.($names[$s->scope_type][$s->scope_id] ?? '#'.$s->scope_id))->values()->all(),
            ])->values()->all(),
        ])->values()->all();
    }

    /** @return array<string, mixed> branches/zones/pops and assignable roles for the scope pickers */
    public function options(int $actorId): array
    {
        $this->authorizer->ensure($actorId, 'users.manage', readOnly: true);
        $db = DB::connection('tenant');

        return [
            'roles' => $db->table('roles')->orderByDesc('rank')->orderBy('name')->get(['code', 'name', 'rank'])->all(),
            'branches' => $db->table('branches')->where('is_active', true)->orderBy('name')->get(['id', 'name'])->all(),
            'zones' => $db->table('zones')->where('is_active', true)->orderBy('name')->get(['id', 'name'])->all(),
            'pops' => $db->table('pops')->where('is_active', true)->orderBy('name')->get(['id', 'name'])->all(),
        ];
    }

    private function assertCanManage(int $actorId, int $targetId): void
    {
        $actorRank = $this->resolver->maxRank($actorId);
        if ($actorRank < 100 && $this->resolver->maxRank($targetId) >= $actorRank) {
            throw new PermissionException('You can only manage users below your own level.');
        }
    }

    private function activeOwners(): int
    {
        return DB::connection('tenant')->table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->join('users', 'users.id', '=', 'user_roles.user_id')->where('roles.code', 'owner')->where('users.status', 'active')->count();
    }
}
