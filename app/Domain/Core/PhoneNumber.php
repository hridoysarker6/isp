<?php

declare(strict_types=1);

namespace App\Domain\Core;

/** Bangladesh mobile numbers in one shape (01XXXXXXXXX), whatever way the clerk typed them. */
final class PhoneNumber
{
    public static function normalize(string $raw): ?string
    {
        $digits = strtr(trim($raw), ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);
        $digits = (string) preg_replace('/\D+/', '', $digits);
        if (str_starts_with($digits, '880')) {
            $digits = substr($digits, 2);
        }
        if (strlen($digits) === 10 && str_starts_with($digits, '1')) {
            $digits = '0'.$digits;
        }

        return preg_match('/^01[3-9]\d{8}$/', $digits) === 1 ? $digits : null;
    }
}
