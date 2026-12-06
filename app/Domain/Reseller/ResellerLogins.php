<?php

declare(strict_types=1);

namespace App\Domain\Reseller;

use App\Domain\Billing\BusinessClock;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use stdClass;

/** The ISP's staff give a reseller's people their logins. These users carry no staff role, so nothing in the admin area opens for them. */
final class ResellerLogins
{
    public function __construct(private readonly Authorizer $authorizer, private readonly AuditLogger $audit, private readonly BusinessClock $clock) {}

    /** @return array{id: int, email: string} */
    public function add(int $actorId, int $resellerId, string $name, string $email, string $role, string $temporaryPassword): array
    {
        $this->authorizer->ensure($actorId, 'resellers.manage');
        $this->authorizer->ensure($actorId, 'users.manage'); // a login is a user; step-up applies
        if (! in_array($role, ['owner', 'staff'], true)) {
            throw new PermissionException('A reseller login is either owner or staff.');
        }
        if (mb_strlen($temporaryPassword) < 12) {
            throw new PermissionException('The temporary password needs at least 12 characters.');
        }
        $db = DB::connection('tenant');
        $db->table('resellers')->where('id', $resellerId)->first() ?? throw new PermissionException('Unknown reseller.');
        $email = mb_strtolower(trim($email));
        if ($db->table('users')->where('email', $email)->exists()) {
            throw new PermissionException('That email is already used in this ISP.');
        }

        return $db->transaction(function () use ($actorId, $resellerId, $name, $email, $role, $temporaryPassword): array {
            $db = DB::connection('tenant');
            $now = $this->clock->nowUtc();
            $id = (int) $db->table('users')->insertGetId(['name' => trim($name), 'email' => $email, 'password' => Hash::make($temporaryPassword), 'status' => 'active',
                'must_change_password' => true, 'created_at' => $now, 'updated_at' => $now]);
            $db->table('reseller_users')->insert(['user_id' => $id, 'reseller_id' => $resellerId, 'role' => $role, 'created_at' => $now]);
            $this->audit->record($actorId, 'reseller.login_created', 'allowed', 'reseller', $resellerId, meta: ['user_id' => $id, 'role' => $role]);

            return ['id' => $id, 'email' => $email];
        });
    }

    /** @return list<array<string, mixed>> */
    public function list(int $actorId, int $resellerId): array
    {
        $this->authorizer->ensure($actorId, 'resellers.view', readOnly: true);

        return array_values(DB::connection('tenant')->table('reseller_users')->join('users', 'users.id', '=', 'reseller_users.user_id')->where('reseller_id', $resellerId)->orderBy('users.name')
            ->get(['users.id', 'users.name', 'users.email', 'users.status', 'reseller_users.role'])->map(fn (stdClass $u): array => (array) $u)->all());
    }

    public function setActive(int $actorId, int $resellerId, int $userId, bool $active): void
    {
        $this->authorizer->ensure($actorId, 'resellers.manage');
        $this->authorizer->ensure($actorId, 'users.manage');
        $this->own($resellerId, $userId);
        DB::connection('tenant')->table('users')->where('id', $userId)->update($active ? ['status' => 'active'] : ['status' => 'disabled', 'remember_token' => null]);
        $this->audit->record($actorId, $active ? 'reseller.login_enabled' : 'reseller.login_disabled', 'allowed', 'reseller', $resellerId, meta: ['user_id' => $userId]);
    }

    public function resetPassword(int $actorId, int $resellerId, int $userId, string $temporaryPassword): void
    {
        $this->authorizer->ensure($actorId, 'resellers.manage');
        $this->authorizer->ensure($actorId, 'users.manage');
        $this->own($resellerId, $userId);
        if (mb_strlen($temporaryPassword) < 12) {
            throw new PermissionException('The temporary password needs at least 12 characters.');
        }
        DB::connection('tenant')->table('users')->where('id', $userId)->update(['password' => Hash::make($temporaryPassword), 'must_change_password' => true, 'remember_token' => null]);
        $this->audit->record($actorId, 'reseller.login_password_reset', 'allowed', 'reseller', $resellerId, meta: ['user_id' => $userId]);
    }

    private function own(int $resellerId, int $userId): void
    {
        if (! DB::connection('tenant')->table('reseller_users')->where('user_id', $userId)->where('reseller_id', $resellerId)->exists()) {
            throw new PermissionException('That login does not belong to this reseller.');
        }
    }
}
