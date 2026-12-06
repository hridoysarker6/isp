<?php

declare(strict_types=1);

namespace App\Domain\Ledger\Dto;

use Carbon\CarbonImmutable;

final readonly class JournalData
{
    /** @param  list<JournalLineData>  $lines */
    public function __construct(
        public string $type,
        public CarbonImmutable $businessDate,
        public string $idempotencyKey,
        public array $lines,
        public ?string $refType = null,
        public ?int $refId = null,
        public ?string $memo = null,
        public ?int $createdBy = null,
        public ?int $reversalOf = null,
    ) {}

    /** Stable fingerprint to detect an idempotency key reused with different content. */
    public function fingerprint(): string
    {
        return hash('sha256', json_encode([
            $this->type, $this->businessDate->toDateString(), $this->refType, $this->refId, $this->reversalOf,
            array_map(fn (JournalLineData $l): array => [$l->accountCode, $l->debit->minor, $l->credit->minor, $l->partyType, $l->partyId, $l->connectionId], $this->lines),
        ], JSON_THROW_ON_ERROR));
    }
}
