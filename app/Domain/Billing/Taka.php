<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use App\Domain\Permissions\PermissionException;

/** Taka typed by a person ("1,250.50") to poisha, and back to a plain string. Never a float. */
final class Taka
{
    public static function toMinor(string $text): int
    {
        $clean = str_replace([',', ' '], '', trim($text));
        if (preg_match('/^\d{1,9}(\.\d{1,2})?$/', $clean) !== 1) {
            throw new PermissionException('Enter an amount in taka such as 1250 or 1250.50.');
        }
        [$whole, $frac] = array_pad(explode('.', $clean, 2), 2, '0');

        return ((int) $whole) * 100 + (int) str_pad($frac, 2, '0');
    }

    public static function format(int $minor): string
    {
        $sign = $minor < 0 ? '-' : '';
        $abs = abs($minor);

        return $sign.intdiv($abs, 100).'.'.str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }
}
