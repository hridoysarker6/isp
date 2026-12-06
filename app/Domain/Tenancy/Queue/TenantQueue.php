<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Queue;

use App\Domain\Tenancy\CurrentTenant;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Queue;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Carries the tenant with each job. JobProcessing fires before the job is
 * unserialized, so SerializesModels restores models from the right DB.
 */
final class TenantQueue
{
    /** @var list<CurrentTenant|null> */
    private array $stack = [];

    public function __construct(private readonly TenantContext $context) {}

    public function register(): void
    {
        Queue::createPayloadUsing(
            fn (): array => ['tenant_uuid' => $this->context->currentOrNull()?->uuid]
        );

        Event::listen(JobProcessing::class, $this->enter(...));
        foreach ([JobProcessed::class, JobFailed::class, JobExceptionOccurred::class] as $event) {
            Event::listen($event, $this->leave(...));
        }
    }

    private function enter(JobProcessing $event): void
    {
        $this->stack[] = $this->context->currentOrNull();

        $uuid = $event->job->payload()['tenant_uuid'] ?? null;
        if ($uuid === null) {
            $this->context->switchTo(null);

            return;
        }

        $tenant = Tenant::query()->where('uuid', $uuid)->first();
        if ($tenant === null || $tenant->isTerminated()) {
            Log::warning('Dropping job for missing or terminated tenant', ['tenant_uuid' => $uuid]);
            $this->leave();
            throw new RuntimeException("Tenant {$uuid} is not available.");
        }

        $this->context->switchTo($tenant->toCurrent());
    }

    private function leave(): void
    {
        if ($this->stack === []) {
            return;
        }
        $this->context->switchTo(array_pop($this->stack));
    }
}
