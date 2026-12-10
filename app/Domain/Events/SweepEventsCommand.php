<?php

declare(strict_types=1);

namespace App\Domain\Events;

use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Command;

/** Central command for the scheduler: queues a dispatch job per tenant (no tenant queries here). */
final class SweepEventsCommand extends Command
{
    protected $signature = 'events:sweep {--sync : Dispatch in this process}';

    protected $description = 'Pick up pending outbox events for every live tenant';

    public function handle(TenantContext $context): int
    {
        Tenant::query()->whereIn('status', ['trial', 'active', 'readonly', 'suspended'])->each(
            function (Tenant $tenant) use ($context): void {
                if ($tenant->status === 'suspended') {
                    return; // the events stay pending and go out once the ISP is opened again
                }
                $context->run($tenant->toCurrent(), function (): void {
                    $this->option('sync') ? DispatchPendingEventsJob::dispatchSync() : DispatchPendingEventsJob::dispatch();
                });
            }
        );

        return self::SUCCESS;
    }
}
