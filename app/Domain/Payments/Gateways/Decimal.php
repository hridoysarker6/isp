<?php

declare(strict_types=1);

namespace App\Domain\Payments\Gateways;

use App\Domain\Permissions\PermissionException;

/** Providers speak "123.45"; we keep whole poisha. Integer maths only, so no amount is ever rounded by accident. */
final class Decimal
{
    public static function fromMinor(int $minor): string
    {
        return intdiv($minor, 100).'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function toMinor(string|int|null $value): int
    {
        $s = trim((string) $value);
        if (preg_match('/^(\d+)(?:\.(\d{1,}))?$/', $s, $m) !== 1) {
            throw new PermissionException('The provider sent an amount we cannot read.');
        }
        $fraction = $m[2] ?? '';
        // a provider that sends 4 decimals ("100.0000") is fine; one that sends a real fraction of a poisha is not
        if (strlen($fraction) > 2 && trim(substr($fraction, 2), '0') !== '') {
            throw new PermissionException('The provider sent an amount we cannot read.');
        }

        return ((int) $m[1]) * 100 + (int) str_pad(substr($fraction, 0, 2), 2, '0');
    }
}
