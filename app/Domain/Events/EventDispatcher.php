<?php

declare(strict_types=1);

namespace App\Domain\Events;

use App\Domain\Events\Dto\EventEnvelope;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Psr\Clock\ClockInterface;
use stdClass;
use Throwable;

/**
 * Moves pending outbox rows to the queue, one ConsumeEventJob per interested consumer.
 * Crash before commit leaves the row pending (re-dispatched); crash after leaves it
 * dispatched with jobs queued. Duplicates are absorbed by processed_events.
 */
final class EventDispatcher
{
    public function __construct(
        private readonly ConsumerRegistry $consumers,
        private readonly TenantContext $context,
        private readonly ClockInterface $clock,
    ) {}

    /** @return int number of events dispatched */
    public function dispatchPending(int $limit = 100): int
    {
        $db = DB::connection('tenant');
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $count = 0;

        $db->transaction(function () use ($db, $now, $limit, &$count): void {
            $rows = $db->table('domain_events')
                ->where('status', 'pending')->where('available_at', '<=', $now)
                ->orderBy('id')->limit($limit)->lock('for update skip locked')->get();

            foreach ($rows as $row) {
                try {
                    foreach ($this->consumers->forEvent($row->name) as $consumer) {
                        ConsumeEventJob::dispatch($row->id, $consumer->name());
                    }
                } catch (Throwable $e) {
                    // Queue unreachable (e.g. Redis down): keep the row pending and back off.
                    Log::warning('Event dispatch failed', ['event_id' => $row->id, 'error' => $e->getMessage()]);
                    $this->backOff($row, $e);

                    continue;
                }
                $db->table('domain_events')->where('id', $row->id)->update(['status' => 'dispatched', 'dispatched_at' => $now]);
                $count++;
            }
        });

        return $count;
    }

    public function envelope(stdClass $row): EventEnvelope
    {
        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR);

        return new EventEnvelope(
            id: $row->id, name: $row->name, version: (int) $row->version,
            tenantUuid: $this->context->current()->uuid,
            occurredAt: (string) $row->occurred_at, actorType: $row->actor_type, actorId: $row->actor_id,
            correlationId: $row->correlation_id, causationId: $row->causation_id,
            aggregateType: $row->aggregate_type, aggregateId: (int) $row->aggregate_id, aggregateSeq: (int) $row->aggregate_seq,
            payload: $payload,
        );
    }

    private function backOff(stdClass $row, Throwable $e): void
    {
        $attempts = (int) $row->attempts + 1;
        $delay = min(3600, 2 ** min($attempts, 12));
        $next = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->modify("+{$delay} seconds")->format('Y-m-d H:i:s');
        DB::connection('tenant')->table('domain_events')->where('id', $row->id)->update([
            'attempts' => $attempts, 'last_error' => mb_substr($e->getMessage(), 0, 500), 'available_at' => $next,
        ]);
    }
}
