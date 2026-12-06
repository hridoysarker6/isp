<?php

declare(strict_types=1);

namespace App\Domain\Api;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;

/** Keyset ("cursor") pagination on a unique increasing column; the cursor is opaque to clients (docs/14 §২.২). */
final class Cursor
{
    public const MAX = 100;

    /**
     * @param  'asc'|'desc'  $direction
     * @return array{data: list<\stdClass>, meta: array{limit: int, next_cursor: ?string}}
     */
    public static function page(Builder $query, Request $request, string $column = 'id', string $direction = 'asc'): array
    {
        $limit = max(1, min(self::MAX, (int) $request->query('limit', 50)));
        $after = self::decode((string) $request->query('cursor', ''));

        if ($after !== null) {
            $query->where($column, $direction === 'asc' ? '>' : '<', $after);
        }
        $rows = array_values($query->orderBy($column, $direction)->limit($limit + 1)->get()->all());

        $next = null;
        if (count($rows) > $limit) {
            array_pop($rows);
            $next = self::encode($rows[$limit - 1]->{$column});
        }

        return ['data' => $rows, 'meta' => ['limit' => $limit, 'next_cursor' => $next]];
    }

    private static function encode(int|string $value): string
    {
        return rtrim(strtr(base64_encode(json_encode(['v' => $value], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }

    private static function decode(string $cursor): int|string|null
    {
        if ($cursor === '') {
            return null;
        }
        $json = base64_decode(strtr($cursor, '-_', '+/'), true);
        $data = $json === false ? null : json_decode($json, true);
        if (! is_array($data) || ! isset($data['v']) || ! (is_int($data['v']) || is_string($data['v']))) {
            throw new ApiProblem(400, 'request.bad_cursor', 'The cursor is not valid.');
        }

        return $data['v'];
    }
}
