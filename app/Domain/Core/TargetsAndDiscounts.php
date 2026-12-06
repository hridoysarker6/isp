<?php

declare(strict_types=1);

namespace App\Domain\Core;

use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

/** Monthly business targets (with progress) and named discount plans that billing will use later. */
final class TargetsAndDiscounts
{
    public const METRICS = ['new_customers', 'active_customers', 'collection_minor'];

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
    ) {}

    public function setTarget(int $actorId, string $period, int $branchId, string $metric, int $value): void
    {
        $this->authorizer->ensure($actorId, 'targets.set');
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) !== 1) {
            throw new PermissionException('Period must look like 2026-12.');
        }
        if (! in_array($metric, self::METRICS, true)) {
            throw new PermissionException('Unknown target type.');
        }
        if ($value < 0) {
            throw new PermissionException('A target cannot be negative.');
        }
        $db = DB::connection('tenant');
        if ($branchId !== 0 && ! $db->table('branches')->where('id', $branchId)->exists()) {
            throw new PermissionException('Unknown branch.');
        }
        $now = $this->now();
        $db->table('business_targets')->upsert(
            [['period' => $period, 'branch_id' => $branchId, 'metric' => $metric, 'target_value' => $value, 'set_by' => $actorId, 'created_at' => $now, 'updated_at' => $now]],
            ['period', 'branch_id', 'metric'], ['target_value', 'set_by', 'updated_at'],
        );
        $this->audit->record($actorId, 'target.set', 'allowed', 'target', null, meta: ['period' => $period, 'branch' => $branchId, 'metric' => $metric, 'value' => $value]);
    }

    /**
     * Targets of one month with how far the ISP has come. Collection stays 0 until payments exist (Phase 4).
     *
     * @return array<int, array<string, mixed>>
     */
    public function progress(int $actorId, string $period): array
    {
        $this->authorizer->ensure($actorId, 'targets.set', readOnly: true);
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) !== 1) {
            throw new PermissionException('Period must look like 2026-12.');
        }
        $db = DB::connection('tenant');
        $from = $period.'-01';
        $to = date('Y-m-d', (int) strtotime($from.' +1 month'));
        $branches = $db->table('branches')->pluck('name', 'id')->all();

        return $db->table('business_targets')->where('period', $period)->orderBy('branch_id')->orderBy('metric')->get()->map(function ($t) use ($db, $from, $to, $branches): array {
            $q = $db->table('customers');
            if ((int) $t->branch_id !== 0) {
                $q->where('branch_id', $t->branch_id);
            }
            $actual = match ($t->metric) {
                'new_customers' => (int) $q->where('joined_at', '>=', $from)->where('joined_at', '<', $to)->count(),
                'active_customers' => (int) $q->where('status', 'active')->count(),
                default => 0,
            };

            return [
                'branch' => (int) $t->branch_id === 0 ? null : ($branches[$t->branch_id] ?? '#'.$t->branch_id), 'branch_id' => (int) $t->branch_id,
                'metric' => (string) $t->metric, 'target' => (int) $t->target_value, 'actual' => $actual,
            ];
        })->values()->all();
    }

    public function createPlan(int $actorId, string $code, string $name, string $type, int $value, ?int $months, bool $needsApproval): int
    {
        $this->authorizer->ensure($actorId, 'discounts.approve');
        $code = mb_strtoupper(trim($code));
        if (preg_match('/^[A-Z0-9_-]{2,30}$/', $code) !== 1) {
            throw new PermissionException('Code must be 2-30 letters, digits, - or _.');
        }
        if (trim($name) === '') {
            throw new PermissionException('Name is required.');
        }
        if (! in_array($type, ['percent', 'fixed'], true)) {
            throw new PermissionException('Discount type must be percent or fixed.');
        }
        if ($value <= 0 || ($type === 'percent' && $value > 100)) {
            throw new PermissionException($type === 'percent' ? 'A percent discount must be 1-100.' : 'A fixed discount must be above zero.');
        }
        if ($months !== null && $months < 1) {
            throw new PermissionException('Months must be at least 1.');
        }
        $db = DB::connection('tenant');
        if ($db->table('discount_plans')->where('code', $code)->exists()) {
            throw new PermissionException("Discount code {$code} is already used.");
        }
        $now = $this->now();
        $id = (int) $db->table('discount_plans')->insertGetId([
            'code' => $code, 'name' => $name, 'type' => $type, 'value' => $value, 'months' => $months, 'needs_approval' => $needsApproval,
            'is_active' => true, 'created_by' => $actorId, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->audit->record($actorId, 'discount_plan.created', 'allowed', 'discount_plan', $id, meta: ['code' => $code]);

        return $id;
    }

    public function setPlanActive(int $actorId, int $id, bool $active): void
    {
        $this->authorizer->ensure($actorId, 'discounts.approve');
        DB::connection('tenant')->table('discount_plans')->where('id', $id)->update(['is_active' => $active, 'updated_at' => $this->now()]);
        $this->audit->record($actorId, $active ? 'discount_plan.enabled' : 'discount_plan.disabled', 'allowed', 'discount_plan', $id);
    }

    /** @return array<int, array<string, mixed>> */
    public function plans(int $actorId): array
    {
        $this->authorizer->ensure($actorId, 'discounts.apply', readOnly: true);

        return DB::connection('tenant')->table('discount_plans')->orderByDesc('is_active')->orderBy('code')->get()->map(fn ($p): array => [
            'id' => (int) $p->id, 'code' => (string) $p->code, 'name' => (string) $p->name, 'type' => (string) $p->type, 'value' => (int) $p->value,
            'months' => $p->months === null ? null : (int) $p->months, 'needs_approval' => (bool) $p->needs_approval, 'is_active' => (bool) $p->is_active,
        ])->values()->all();
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
