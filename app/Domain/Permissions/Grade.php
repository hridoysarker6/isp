<?php

declare(strict_types=1);

namespace App\Domain\Permissions;

/** Matrix marks from docs/13 §২.৩: ● full, ◐ limited (limits/approval apply), ○ view only. */
enum Grade: string
{
    case Full = 'full';
    case Limited = 'limited';
    case View = 'view';

    public static function fromMark(string $mark): ?self
    {
        return match ($mark) {
            'F' => self::Full,
            'L' => self::Limited,
            'V' => self::View,
            default => null,
        };
    }

    public function rank(): int
    {
        return match ($this) {
            self::Full => 3,
            self::Limited => 2,
            self::View => 1,
        };
    }
}
