<?php

declare(strict_types=1);

namespace App\Domain\Auth;

use App\Domain\Core\PhoneNumber;
use App\Domain\Permissions\PermissionException;
use Illuminate\Support\Facades\DB;

/** The mobile number (and optional email) a new or changed login may use: tidy, valid and not taken. */
final class LoginIdentifier
{
    /**
     * @return array{phone: ?string, email: ?string}
     */
    public function check(?string $phone, ?string $email, ?int $exceptUserId = null): array
    {
        $email = $email === null || trim($email) === '' ? null : mb_strtolower(trim($email));
        $clean = null;
        if ($phone !== null && trim($phone) !== '') {
            $clean = PhoneNumber::normalize($phone) ?? throw new PermissionException('Enter a Bangladeshi mobile number, like 01712345678.');
        }
        if ($clean === null && $email === null) {
            throw new PermissionException('A mobile number is needed to sign in.');
        }

        $taken = fn (string $column, string $value): bool => DB::connection('tenant')->table('users')->where($column, $value)
            ->when($exceptUserId !== null, fn ($q) => $q->where('id', '!=', $exceptUserId))->exists();
        if ($clean !== null && $taken('phone', $clean)) {
            throw new PermissionException('That mobile number is already used in this ISP.');
        }
        if ($email !== null && $taken('email', $email)) {
            throw new PermissionException('That email is already used in this ISP.');
        }

        return ['phone' => $clean, 'email' => $email];
    }
}
