<?php

declare(strict_types=1);

namespace App\Domain\Events\Dto;

/** What a consumer receives (docs/14 §8.1). */
final readonly class EventEnvelope
{
    /** @param  array<string, mixed>  $payload */
    public function __construct(
        public string $id,
        public string $name,
        public int $version,
        public string $tenantUuid,
        public string $occurredAt,
        public string $actorType,
        public ?string $actorId,
        public ?string $correlationId,
        public ?string $causationId,
        public string $aggregateType,
        public int $aggregateId,
        public int $aggregateSeq,
        public array $payload,
    ) {}
}
