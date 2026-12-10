<?php

declare(strict_types=1);

namespace App\Domain\Saas;

use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

/** One row per tenant per day: the basis of the SaaS bill and of the usage alerts. Safe to run twice a day (upsert). */
final class SnapshotUsageCommand extends Command
{
    protected $signature = 'saas:snapshot';

    protected $description = 'Record today\'s usage numbers of every ISP';

    public function handle(TenantContext $context, ClockInterface $clock): int
    {
        $today = $clock->now()->format('Y-m-d');
        $monthStart = CarbonImmutable::instance($clock->now())->setTimezone('Asia/Dhaka')->startOfMonth()->utc();
        $n = 0;
        Tenant::query()->whereNotIn('status', ['provisioning', 'terminated'])->each(function (Tenant $tenant) use ($context, $today, $monthStart, &$n): void {
            $u = $context->run($tenant->toCurrent(), function () use ($monthStart): array {
                $db = DB::connection('tenant');

                return [
                    'staff_users' => $db->table('users')->where('status', 'active')->count(),
                    'active_customers' => $db->table('customers')->where('status', 'active')->count(),
                    'total_customers' => $db->table('customers')->count(),
                    'sms_sent' => $db->table('sms_messages')->where('status', 'sent')->where('sent_at', '>=', $monthStart)->count(),
                    'routers' => $db->table('routers')->count(),
                ];
            });
            DB::connection('central')->table('saas_usage_snapshots')->upsert(
                [['tenant_id' => $tenant->id, 'snap_date' => $today, ...$u, 'created_at' => now()]],
                ['tenant_id', 'snap_date'], array_keys($u),
            );
            $n++;
        });
        $this->info("Snapshots: {$n}");

        return self::SUCCESS;
    }
}
