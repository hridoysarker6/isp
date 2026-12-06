<?php

declare(strict_types=1);

namespace App\Domain\Events;

use App\Domain\Events\Dto\EventEnvelope;

/**
 * Consumers must be idempotent and must never write journals (docs/14 §8.2 #9).
 * handle() runs in a transaction together with the processed_events row, so
 * DB effects happen exactly once even though delivery is at-least-once.
 */
interface EventConsumer
{
    /** Stable name stored in processed_events. */
    public function name(): string;

    /** @return list<string> event names this consumer wants */
    public function handles(): array;

    public function handle(EventEnvelope $event): void;
}
