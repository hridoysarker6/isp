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
    ) {}

    /** @return array<string, mixed> */
    public function create(int $actorId, string $name, string $email, string $roleCode, string $temporaryPassword): array
    {
        $this->authorizer->ensure($actorId, 'users.manage');
        $email = mb_strtolower(trim($email));
        if (TenantUser::query()->where('email', $email)->exists()) {
            throw new PermissionException('That email is already used in this ISP.');
        }
        $this->entitlements->ensureRoom('staff', TenantUser::query()->where('status', 'active')->count());

        return DB::connection('tenant')->transaction(function () use ($actorId, $name, $email, $roleCode, $temporaryPassword): array {
            $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $id = (int) DB::connection('tenant')->table('users')->insertGetId([
                'name' => $name, 'email' => $email, 'password' => Hash::make($temporaryPassword),
                'status' => 'active', 'must_change_password' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->roles->assignRole($actorId, $id, $roleCode, [['type' => 'all']]);
            $this->audit->record($actorId, 'user.created', 'allowed', 'user', $id, via: 'web', meta: ['role' => $roleCode]);

            return ['id' => $id, 'email' => $email];
        });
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
        $roles = DB::connection('tenant')->table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->select('user_roles.user_id', 'roles.code', 'roles.name')->get()->groupBy('user_id');

        return DB::connection('tenant')->table('users')->orderBy('name')->get()->map(fn ($u): array => [
            'id' => (int) $u->id, 'name' => $u->name, 'email' => $u->email, 'status' => $u->status,
            'last_login_at' => $u->last_login_at,
            'roles' => ($roles[$u->id] ?? collect())->map(fn ($r): array => ['code' => $r->code, 'name' => $r->name])->values()->all(),
        ])->values()->all();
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
