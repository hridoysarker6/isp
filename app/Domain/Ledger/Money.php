<?php

declare(strict_types=1);

namespace App\Domain\Ledger;

use InvalidArgumentException;
use OverflowException;

/** BDT amount in poisha (minor units). Never a float. */
final readonly class Money
{
    private function __construct(public int $minor) {}

    public static function ofMinor(int $minor): self
    {
        return new self($minor);
    }

    public static function zero(): self
    {
        return new self(0);
    }

    public function plus(self $other): self
    {
        return new self(self::checked($this->minor + $other->minor));
    }

    public function minus(self $other): self
    {
        return new self(self::checked($this->minor - $other->minor));
    }

    public function negated(): self
    {
        return new self(-$this->minor);
    }

    public function abs(): self
    {
        return new self(abs($this->minor));
    }

    public function isZero(): bool
    {
        return $this->minor === 0;
    }

    public function isPositive(): bool
    {
        return $this->minor > 0;
    }

    public function isNegative(): bool
    {
        return $this->minor < 0;
    }

    public function equals(self $other): bool
    {
        return $this->minor === $other->minor;
    }

    public function compareTo(self $other): int
    {
        return $this->minor <=> $other->minor;
    }

    /** this * numerator / denominator, rounded once, half away from zero. */
    public function mulDivRound(int $numerator, int $denominator): self
    {
        return new self(self::mulDivRoundInt($this->minor, $numerator, $denominator));
    }

    /** Round-half-away-from-zero of a*b/c using integers only; symmetric for negatives (docs/10 §Money). */
    public static function mulDivRoundInt(int $a, int $b, int $c): int
    {
        if ($c === 0) {
            throw new InvalidArgumentException('Division by zero.');
        }

        $negative = (($a < 0) xor ($b < 0) xor ($c < 0));
        [$a, $b, $c] = [abs($a), abs($b), abs($c)];

        // Integer-only overflow guards: a*b*2 + c must fit in 64 bits.
        if ($a !== 0 && $b > intdiv(intdiv(PHP_INT_MAX - $c, 2), $a)) {
            throw new OverflowException('Money multiplication overflows 64 bits.');
        }
        if ($c > intdiv(PHP_INT_MAX, 2)) {
            throw new OverflowException('Money divisor too large.');
        }
        $doubled = $a * $b * 2;

        $result = intdiv($doubled + $c, $c * 2);

        return $negative ? -$result : $result;
    }

    private static function checked(int|float $value): int
    {
        if (! is_int($value)) {
            throw new OverflowException('Money arithmetic overflows 64 bits.');
        }

        return $value;
    }
}
