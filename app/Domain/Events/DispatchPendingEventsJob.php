<?php

declare(strict_types=1);

namespace App\Domain\Events;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Runs in a tenant context (tenant_uuid travels in the payload). */
final class DispatchPendingEventsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function handle(EventDispatcher $dispatcher): void
    {
        while ($dispatcher->dispatchPending(100) === 100) {
            // drain
        }
    }
}
