<?php

declare(strict_types=1);

namespace App\Domain\Encryption;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/** Dispatched with a tenant context (the queue payload carries it). Continues itself until the tenant is drained. */
final class ReencryptTenantJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function handle(KeyRotator $rotator): void
    {
        if ($rotator->reencryptBatch() > 0) {
            self::dispatch();

            return;
        }
        $rotator->retireDrained();
    }
}
