<?php

declare(strict_types=1);

namespace App\Domain\Permissions;

use Illuminate\Database\Query\Builder;

/**
 * Limits a list query to the records the user may see (docs/13 §৮): a branch manager gets only
 * their branch, a collector only what is assigned to them. No matching scope means no rows.
 */
final class ScopedQuery
{
    /** Column names of the table being listed. */
    public const DEFAULT_COLUMNS = [
        'branch' => 'branch_id', 'zone' => 'zone_id', 'pop' => 'pop_id', 'reseller' => 'reseller_id',
        'own' => 'created_by', 'assigned' => 'assigned_to',
    ];

    public function __construct(private readonly PermissionResolver $resolver) {}

    /** @param array<string, string> $columns */
    public function apply(Builder $query, int $userId, string $permission, array $columns = self::DEFAULT_COLUMNS): Builder
    {
        $scopes = $this->resolver->scopesFor($userId, $permission);
        if ($scopes === []) {
            return $query->whereRaw('1 = 0');
        }
        foreach ($scopes as $s) {
            if ($s['type'] === 'all') {
                return $query;
            }
        }

        return $query->where(function (Builder $w) use ($scopes, $userId, $columns): void {
            foreach ($scopes as $s) {
                $column = $columns[$s['type']] ?? null;
                if ($column === null) {
                    continue; // a scope this table cannot express grants nothing
                }
                in_array($s['type'], ['own', 'assigned'], true)
                    ? $w->orWhere($column, $userId)
                    : $w->orWhere($column, $s['id']);
            }
        });
    }
}
