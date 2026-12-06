<?php

declare(strict_types=1);

namespace App\Domain\Events\Dto;

/** What a producer hands to EventPublisher. IDs and amounts only; no secrets (docs/14 §8.2). */
final readonly class EventData
{
    /** @param  array<string, mixed>  $payload */
    public function __construct(
        public string $name,
        public string $aggregateType,
        public int $aggregateId,
        public array $payload,
        public string $actorType = 'system',
        public ?string $actorId = null,
        public ?string $causationId = null,
    ) {}
}
