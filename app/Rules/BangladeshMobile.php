<?php

declare(strict_types=1);

namespace App\Rules;

use App\Domain\Core\PhoneNumber;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

final class BangladeshMobile implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || PhoneNumber::normalize($value) === null) {
            $fail(__('Enter a Bangladeshi mobile number, like 01712345678.'));
        }
    }
}
