<?php

declare(strict_types=1);

namespace App\Domain\Operations;

use App\Domain\Tenancy\CentralJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/** Queued by the scheduler every minute: when it runs, both the scheduler and a queue worker are alive. */
final class QueueHeartbeatJob implements CentralJob, ShouldQueue
{
    use Queueable;

    public const KEY = 'heartbeat.queue';

    public function handle(): void
    {
        Cache::store('central')->forever(self::KEY, time());
    }
}
