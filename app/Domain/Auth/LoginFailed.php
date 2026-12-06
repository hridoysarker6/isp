<?php

declare(strict_types=1);

namespace App\Domain\Auth;

use RuntimeException;

final class LoginFailed extends RuntimeException
{
    public function __construct(string $message, public readonly bool $locked = false, public readonly int $retryAfterSeconds = 0)
    {
        parent::__construct($message);
    }

    /** One message for unknown user, wrong password and disabled user: no account enumeration. */
    public static function invalid(): self
    {
        return new self('These credentials do not match our records.');
    }

    public static function locked(int $seconds): self
    {
        $minutes = max(1, (int) ceil($seconds / 60));

        return new self("Too many failed attempts. Try again in {$minutes} minute(s).", true, $seconds);
    }
}
