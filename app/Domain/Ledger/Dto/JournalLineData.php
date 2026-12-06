<?php

declare(strict_types=1);

namespace App\Domain\Ledger\Dto;

use App\Domain\Ledger\Money;
use InvalidArgumentException;

final readonly class JournalLineData
{
    public function __construct(
        public string $accountCode,
        public Money $debit,
        public Money $credit,
        public ?string $partyType = null,
        public ?int $partyId = null,
        public ?int $connectionId = null,
    ) {
        if ($debit->isNegative() || $credit->isNegative() || $debit->isPositive() === $credit->isPositive()) {
            throw new InvalidArgumentException('A journal line must have exactly one positive side.');
        }
    }

    public static function debit(string $account, Money $amount, ?string $partyType = null, ?int $partyId = null, ?int $connectionId = null): self
    {
        return new self($account, $amount, Money::zero(), $partyType, $partyId, $connectionId);
    }

    public static function credit(string $account, Money $amount, ?string $partyType = null, ?int $partyId = null, ?int $connectionId = null): self
    {
        return new self($account, Money::zero(), $amount, $partyType, $partyId, $connectionId);
    }
}
