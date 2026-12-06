<?php

declare(strict_types=1);

namespace App\Domain\Migration;

/** Turns messy spreadsheet cells into clean values: Bangla digits, dates, taka amounts. */
final class Normalizer
{
    private const BN = ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9'];

    public static function digits(string $v): string
    {
        return strtr($v, self::BN);
    }

    /** @return string|null Y-m-d, or null when it cannot be read */
    public static function date(string $v, string $order = 'dmy'): ?string
    {
        $v = trim(self::digits($v));
        if ($v === '') {
            return null;
        }
        if (preg_match('/^\d{5}$/', $v) === 1 && (int) $v > 20000 && (int) $v < 80000) { // Excel serial day
            return gmdate('Y-m-d', ((int) $v - 25569) * 86400);
        }
        if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})/', $v, $m) === 1) {
            return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]) : null;
        }
        if (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4}|\d{2})/', $v, $m) === 1) {
            [$a, $b] = $order === 'mdy' ? [(int) $m[2], (int) $m[1]] : [(int) $m[1], (int) $m[2]];
            $y = (int) $m[3] < 100 ? 2000 + (int) $m[3] : (int) $m[3];

            return checkdate($b, $a, $y) ? sprintf('%04d-%02d-%02d', $y, $b, $a) : null;
        }

        return null;
    }

    /** "৳ 1,200.5", "Tk 500", "(300)" -> poisha. Pure string work: no float ever touches money. */
    public static function minor(string $v): ?int
    {
        $v = trim(self::digits($v));
        if ($v === '') {
            return 0;
        }
        $neg = str_starts_with($v, '-') || (str_starts_with($v, '(') && str_ends_with($v, ')'));
        $v = (string) preg_replace('/[^\d.]/', '', str_ireplace(['tk', 'taka', '৳', ','], '', $v));
        if ($v === '' || substr_count($v, '.') > 1) {
            return null;
        }
        [$whole, $frac] = array_pad(explode('.', $v, 2), 2, '');
        if ($whole === '') {
            $whole = '0';
        }
        $minor = ((int) $whole) * 100 + (int) str_pad(substr($frac, 0, 2), 2, '0');

        return $neg ? -$minor : $minor;
    }

    /** Names pasted from Bijoy-era systems show up as Latin-1 symbols; flag them instead of importing garbage. */
    public static function looksBroken(string $v): bool
    {
        return preg_match_all('/[\x{00A1}-\x{00FF}]/u', $v) >= 2;
    }
}
