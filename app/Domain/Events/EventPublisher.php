<?php

declare(strict_types=1);

namespace App\Domain\Events;

use App\Domain\Events\Dto\EventData;
use App\Domain\Ledger\LedgerException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Psr\Clock\ClockInterface;

/**
 * Writes the outbox row in the caller's business transaction (docs/14 §8.2 #1).
 * A hint job is queued only after commit; if that is lost the scheduler sweep finds the row.
 */
final class EventPublisher
{
    public function __construct(
        private readonly EventCatalog $catalog,
        private readonly CorrelationContext $correlation,
        private readonly ClockInterface $clock,
    ) {}

    /** @return string the event id (ULID) */
    public function publish(EventData $event): string
    {
        $db = DB::connection('tenant');
        if ($db->transactionLevel() < 1) {
            throw new LedgerException('Events must be published inside the business DB transaction.');
        }

        $this->catalog->validate($event->name, $event->payload);

        $id = (string) Str::ulid();
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');

        // Per-aggregate sequence; the unique key makes a concurrent writer retry instead of duplicating.
        $seq = 1 + (int) $db->table('domain_events')
            ->where('aggregate_type', $event->aggregateType)->where('aggregate_id', $event->aggregateId)
            ->lockForUpdate()->max('aggregate_seq');

        $db->table('domain_events')->insert([
            'id' => $id,
            'name' => $event->name,
            'version' => $this->catalog->version($event->name),
            'aggregate_type' => $event->aggregateType,
            'aggregate_id' => $event->aggregateId,
            'aggregate_seq' => $seq,
            'actor_type' => $event->actorType,
            'actor_id' => $event->actorId,
            'correlation_id' => $this->correlation->id(),
            'causation_id' => $event->causationId,
            'payload' => json_encode($event->payload, JSON_THROW_ON_ERROR),
            'status' => 'pending',
            'attempts' => 0,
            'occurred_at' => $now,
            'available_at' => $now,
        ]);

        $db->afterCommit(function (): void {
            DispatchPendingEventsJob::dispatch();
        });

        return $id;
    }
}
