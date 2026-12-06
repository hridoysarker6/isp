<?php

declare(strict_types=1);

namespace App\Domain\Events;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/** Runs one consumer for one event, exactly once per (consumer, event). */
final class ConsumeEventJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [5, 30, 120, 600];

    public function __construct(public readonly string $eventId, public readonly string $consumerName) {}

    public function handle(ConsumerRegistry $consumers, EventDispatcher $dispatcher): void
    {
        $consumer = $consumers->get($this->consumerName);
        $row = DB::connection('tenant')->table('domain_events')->where('id', $this->eventId)->first();
        if ($consumer === null || $row === null) {
            return;
        }

        try {
            DB::connection('tenant')->transaction(function () use ($consumer, $row, $dispatcher): void {
                DB::connection('tenant')->table('processed_events')->insert([
                    'consumer' => $this->consumerName, 'event_id' => $this->eventId, 'processed_at' => now()->utc(),
                ]);
                $consumer->handle($dispatcher->envelope($row));
            });
        } catch (UniqueConstraintViolationException) {
            // Already processed: at-least-once delivery, exactly-once effect.
        }
    }
}
