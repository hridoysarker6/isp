<?php

declare(strict_types=1);

namespace App\Domain\Operations;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;

/** One housekeeping task for the ISP it was dispatched in (the tenant travels in the payload). */
final class RunTenantTaskJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(public readonly string $task) {}

    /** @return list<object> */
    public function middleware(): array
    {
        $uuid = app(TenantContext::class)->currentOrNull()->uuid ?? 'none';

        return [
            // the same task never runs twice at once for one ISP
            (new WithoutOverlapping("tenant-task:{$uuid}:{$this->task}"))->dontRelease()->expireAfter(900),
            new LimitTenantConcurrency,
        ];
    }

    public function handle(TenantTasks $tasks): void
    {
        // queued before the ISP was suspended: drop it, the next run after reopening picks the work up
        if (in_array($this->task, TenantTasks::PAUSED_WHEN_SUSPENDED, true) && app(TenantContext::class)->currentOrNull()?->status === 'suspended') {
            Log::info('tenant task skipped, ISP suspended', ['task' => $this->task]);

            return;
        }
        $result = $tasks->run($this->task);
        Log::info('tenant task finished', ['task' => $this->task] + $result);
    }
}
