<?php

declare(strict_types=1);

namespace App\Domain\Saas;

use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

/** One row per tenant per day: the basis of the SaaS bill. Safe to run twice a day (upsert). */
final class SnapshotUsageCommand extends Command
{
    protected $signature = 'saas:snapshot';

    protected $description = 'Record today\'s usage numbers of every ISP';

    public function handle(TenantContext $context, ClockInterface $clock): int
    {
        $today = $clock->now()->format('Y-m-d');
        $n = 0;
        Tenant::query()->whereNotIn('status', ['provisioning', 'terminated'])->each(function (Tenant $tenant) use ($context, $today, &$n): void {
            $staff = $context->run($tenant->toCurrent(), fn (): int => DB::connection('tenant')->table('users')->where('status', 'active')->count());
            DB::connection('central')->table('saas_usage_snapshots')->upsert(
                [['tenant_id' => $tenant->id, 'snap_date' => $today, 'staff_users' => $staff, 'created_at' => now()]],
                ['tenant_id', 'snap_date'], ['staff_users'],
            );
            $n++;
        });
        $this->info("Snapshots: {$n}");

        return self::SUCCESS;
    }
}
