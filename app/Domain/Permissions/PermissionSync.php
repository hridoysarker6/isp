<?php

declare(strict_types=1);

namespace App\Domain\Permissions;

use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

/**
 * Creates or refreshes the system role templates from the matrix. New permissions reach system
 * roles only; custom roles are never touched (docs/13 §১৩, deny by default).
 */
final class PermissionSync
{
    public function __construct(private readonly ClockInterface $clock, private readonly PermissionResolver $resolver) {}

    public function sync(): void
    {
        $db = DB::connection('tenant');
        $roleIds = [];
        $db->transaction(function () use ($db, &$roleIds): void {
            $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $ids = [];
            foreach (PermissionMatrix::ROLES as $code) {
                $meta = PermissionMatrix::ROLE_META[$code];
                $db->table('roles')->upsert(
                    [['code' => $code, 'name' => $meta['name'], 'is_system' => true, 'rank' => $meta['rank'], 'created_at' => $now, 'updated_at' => $now]],
                    ['code'], ['name', 'is_system', 'rank', 'updated_at'],
                );
                $ids[$code] = (int) $db->table('roles')->where('code', $code)->value('id');
            }

            $roleIds = array_values($ids);
            $rows = [];
            foreach (PermissionMatrix::permissions() as $permission) {
                foreach (PermissionMatrix::grades($permission) as $role => $grade) {
                    $rows[] = ['role_id' => $ids[$role], 'permission' => $permission, 'grade' => $grade->value];
                }
            }
            foreach (array_chunk($rows, 200) as $chunk) {
                $db->table('role_permissions')->upsert($chunk, ['role_id', 'permission'], ['grade']);
            }
            // a permission dropped from the matrix is removed from system roles
            $db->table('role_permissions')->whereIn('role_id', array_values($ids))
                ->whereNotIn('permission', PermissionMatrix::permissions())->delete();

            foreach (PermissionMatrix::DEFAULT_LIMITS as $role => $limits) {
                foreach ($limits as $key => $value) {
                    // defaults only; an owner's later edit is kept
                    $db->table('role_limits')->insertOrIgnore([
                        'role_id' => $ids[$role], 'key' => $key, 'value' => $value,
                        'unit' => str_ends_with($key, '_minor') ? 'minor' : 'count',
                    ]);
                }
            }
        });
        // people already signed in hold a cached copy of their rights; a new permission must show up for them too
        foreach ($roleIds as $id) {
            $this->resolver->forgetRole($id);
        }
    }
}
