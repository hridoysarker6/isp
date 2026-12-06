<?php

declare(strict_types=1);

namespace App\Domain\Permissions;

use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

/** Protected values are shown masked; the full value is for those who may reveal it, and every reveal is logged. */
final class FieldMask
{
    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly ClockInterface $clock,
    ) {}

    public static function phone(?string $v): ?string
    {
        return self::keepEnds($v, 3, 3);
    }

    public static function nid(?string $v): ?string
    {
        return self::keepEnds($v, 0, 3);
    }

    public static function email(?string $v): ?string
    {
        if ($v === null || ! str_contains($v, '@')) {
            return $v;
        }
        [$local, $domain] = explode('@', $v, 2);

        return mb_substr($local, 0, 1).str_repeat('*', max(1, mb_strlen($local) - 1)).'@'.$domain;
    }

    /** Returns the clear value after checking the permission; writes who asked, what and why. */
    public function reveal(int $userId, string $permission, string $subjectType, int $subjectId, string $field, string $value, string $reason, ?string $ip = null): string
    {
        $this->authorizer->ensure($userId, $permission);
        if (trim($reason) === '') {
            throw new PermissionException('A reason is required to see this value.');
        }
        DB::connection('tenant')->table('data_access_logs')->insert([
            'user_id' => $userId, 'subject_type' => $subjectType, 'subject_id' => $subjectId, 'field' => $field,
            'reason' => mb_substr($reason, 0, 255), 'ip' => $ip,
            'created_at' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        ]);

        return $value;
    }

    private static function keepEnds(?string $v, int $head, int $tail): ?string
    {
        if ($v === null || $v === '') {
            return $v;
        }
        $len = mb_strlen($v);
        if ($len <= $head + $tail) {
            return str_repeat('*', $len);
        }

        return mb_substr($v, 0, $head).str_repeat('*', $len - $head - $tail).($tail > 0 ? mb_substr($v, -$tail) : '');
    }
}
