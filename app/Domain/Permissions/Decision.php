<?php

declare(strict_types=1);

namespace App\Domain\Permissions;

final readonly class Decision
{
    public function __construct(public Outcome $outcome, public string $reason = '') {}

    public static function allow(): self
    {
        return new self(Outcome::Allow);
    }

    public static function deny(string $reason): self
    {
        return new self(Outcome::Deny, $reason);
    }

    public function allowed(): bool
    {
        return $this->outcome === Outcome::Allow;
    }
}
