<?php

declare(strict_types=1);

namespace App\Domain\Saas;

use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * How close each ISP is to what its plan includes, from the latest daily snapshot. 80% and up is a warning; at or above
 * the limit it is "full". Customers are different: going past the included number is allowed but is billed, so it is
 * "over" and means extra charges rather than a block.
 */
final class UsageAlerts
{
    public const WARN_AT = 80;

    /** @var array<string, string> */
    private const LABELS = ['staff' => 'Staff users', 'routers' => 'Routers', 'sms' => 'SMS this month', 'customers' => 'Active customers'];

    /**
     * @param  array<string, mixed>|null  $limits  the plan's limits JSON
     * @return list<array{key: string, label: string, used: int, limit: int, pct: int, level: string}>
     */
    public function meters(?array $limits, int $includedCustomers, ?stdClass $snap): array
    {
        if ($snap === null) {
            return [];
        }
        $pairs = [
            'staff' => [(int) $snap->staff_users, (int) ($limits['staff'] ?? 0)],
            'routers' => [(int) $snap->routers, (int) ($limits['routers'] ?? 0)],
            'sms' => [(int) $snap->sms_sent, (int) ($limits['sms'] ?? 0)],
            'customers' => [(int) $snap->active_customers, $includedCustomers],
        ];
        $out = [];
        foreach ($pairs as $key => [$used, $limit]) {
            if ($limit < 1) {
                continue; // no limit set for this one
            }
            $pct = intdiv($used * 100, $limit);
            $level = $used >= $limit ? ($key === 'customers' ? 'over' : 'full') : ($pct >= self::WARN_AT ? 'warn' : 'ok');
            $out[] = ['key' => $key, 'label' => self::LABELS[$key], 'used' => $used, 'limit' => $limit, 'pct' => min($pct, 999), 'level' => $level];
        }

        return $out;
    }

    /** @return list<array{key: string, label: string, used: int, limit: int, pct: int, level: string}> */
    public function forTenant(int $tenantId): array
    {
        $db = DB::connection('central');
        $plan = $db->table('saas_subscriptions')->join('saas_plans', 'saas_plans.id', '=', 'saas_subscriptions.plan_id')->where('saas_subscriptions.tenant_id', $tenantId)
            ->first(['saas_plans.limits', 'saas_plans.included_customers']);
        $snap = $db->table('saas_usage_snapshots')->where('tenant_id', $tenantId)->orderByDesc('snap_date')->first();
        if ($plan === null) {
            return [];
        }

        return $this->meters($this->decode($plan->limits), (int) $plan->included_customers, $snap);
    }

    /**
     * Every ISP that has at least one meter at warning or worse, the most stretched first.
     *
     * @return list<array<string, mixed>>
     */
    public function attention(): array
    {
        $db = DB::connection('central');
        $latest = $db->table('saas_usage_snapshots')->selectRaw('tenant_id, MAX(snap_date) as d')->groupBy('tenant_id');
        $rows = $db->table('tenants')->join('saas_subscriptions', 'saas_subscriptions.tenant_id', '=', 'tenants.id')->join('saas_plans', 'saas_plans.id', '=', 'saas_subscriptions.plan_id')
            ->joinSub($latest, 'l', 'l.tenant_id', '=', 'tenants.id')->join('saas_usage_snapshots as s', fn ($j) => $j->on('s.tenant_id', '=', 'l.tenant_id')->on('s.snap_date', '=', 'l.d'))
            ->whereNotIn('tenants.status', ['terminated', 'provisioning'])
            ->get(['tenants.id', 'tenants.name', 'tenants.slug', 'tenants.status', 'saas_plans.name as plan', 'saas_plans.limits', 'saas_plans.included_customers',
                's.snap_date', 's.staff_users', 's.active_customers', 's.sms_sent', 's.routers']);

        $out = [];
        foreach ($rows as $r) {
            $meters = $this->meters($this->decode($r->limits), (int) $r->included_customers, $r);
            $flagged = array_values(array_filter($meters, fn (array $m): bool => $m['level'] !== 'ok'));
            if ($flagged === []) {
                continue;
            }
            $out[] = ['id' => (int) $r->id, 'name' => (string) $r->name, 'slug' => (string) $r->slug, 'status' => (string) $r->status, 'plan' => (string) $r->plan,
                'as_of' => (string) $r->snap_date, 'meters' => $meters, 'worst' => max(array_column($flagged, 'pct'))];
        }
        usort($out, fn (array $a, array $b): int => $b['worst'] <=> $a['worst']);

        return $out;
    }

    /** @return array<string, mixed>|null */
    private function decode(mixed $json): ?array
    {
        if (is_array($json)) {
            return $json;
        }
        $d = is_string($json) ? json_decode($json, true) : null;

        return is_array($d) ? $d : null;
    }
}
