<?php

declare(strict_types=1);

namespace App\Domain\Operations;

use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Command;

/** Scheduler entry point: one job per live ISP, nothing tenant-specific happens in this process. */
final class RunTenantTaskCommand extends Command
{
    protected $signature = 'tenants:run {task : one of '.'approvals.expire, ledger.verify, events.prune, idempotency.prune, network.dispatch, network.sessions, network.reconcile'.'} {--sync : Run in this process instead of queueing}';

    protected $description = 'Run a housekeeping task for every live ISP';

    public function handle(TenantContext $context, TenantTasks $tasks): int
    {
        $task = (string) $this->argument('task');
        if (! in_array($task, TenantTasks::NAMES, true)) {
            $this->error("Unknown task {$task}. Known: ".implode(', ', TenantTasks::NAMES));

            return self::FAILURE;
        }

        $n = 0;
        $failed = 0;
        $skipped = 0;
        $paused = in_array($task, TenantTasks::PAUSED_WHEN_SUSPENDED, true);
        Tenant::query()->whereIn('status', ['trial', 'active', 'readonly', 'suspended'])->each(
            function (Tenant $tenant) use ($context, $tasks, $task, $paused, &$n, &$failed, &$skipped): void {
                if ($paused && $tenant->status === 'suspended') {
                    $skipped++;

                    return;
                }
                $context->run($tenant->toCurrent(), function () use ($tasks, $task, $tenant, &$n, &$failed): void {
                    if (! $this->option('sync')) {
                        RunTenantTaskJob::dispatch($task);
                        $n++;

                        return;
                    }
                    try {
                        $this->line("{$tenant->slug}: ".json_encode($tasks->run($task)));
                        $n++;
                    } catch (\Throwable $e) {
                        $failed++;
                        $this->error("{$tenant->slug}: {$e->getMessage()}");
                    }
                });
            }
        );
        $this->info("{$task}: {$n} tenant(s)".($failed > 0 ? ", {$failed} failed" : '').($skipped > 0 ? ", {$skipped} suspended skipped" : ''));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
