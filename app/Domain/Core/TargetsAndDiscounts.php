<?php

declare(strict_types=1);

namespace App\Domain\Core;

use App\Domain\Billing\BusinessClock;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use Carbon\CarbonImmutable;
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
     * Targets of one month with how far the ISP has come, whether that is on pace, and what the month will end at.
     *
     * @return array<int, array<string, mixed>>
     */
    public function progress(int $actorId, string $period): array
    {
        $this->authorizer->ensure($actorId, 'targets.set', readOnly: true);
        $this->assertPeriod($period);
        $db = DB::connection('tenant');
        $branches = $db->table('branches')->pluck('name', 'id')->all();

        return $db->table('business_targets')->where('period', $period)->orderBy('branch_id')->orderBy('metric')->get()->map(function ($t) use ($branches, $period): array {
            $branchId = (int) $t->branch_id;
            $target = (int) $t->target_value;
            $actual = $this->actual((string) $t->metric, $branchId, $period);

            return [
                'branch' => $branchId === 0 ? null : ($branches[$branchId] ?? '#'.$branchId), 'branch_id' => $branchId,
                'metric' => (string) $t->metric, 'target' => $target, 'actual' => $actual,
            ] + $this->pace($period, $target, $actual);
        })->values()->all();
    }

    /**
     * The last few months for the whole ISP, newest first: each target with what was reached.
     *
     * @return array<int, array<string, mixed>>
     */
    public function history(int $actorId, string $endPeriod, int $months = 6): array
    {
        $this->authorizer->ensure($actorId, 'targets.set', readOnly: true);
        $this->assertPeriod($endPeriod);
        $months = max(1, min(24, $months));
        $db = DB::connection('tenant');
        $out = [];
        for ($i = 0; $i < $months; $i++) {
            $period = date('Y-m', (int) strtotime($endPeriod.'-01 -'.$i.' month'));
            $rows = [];
            foreach ($db->table('business_targets')->where('period', $period)->where('branch_id', 0)->orderBy('metric')->get() as $t) {
                $target = (int) $t->target_value;
                $actual = $this->actual((string) $t->metric, 0, $period);
                $rows[] = ['metric' => (string) $t->metric, 'target' => $target, 'actual' => $actual] + $this->pace($period, $target, $actual);
            }
            $out[] = ['period' => $period, 'rows' => $rows];
        }

        return $out;
    }

    private function assertPeriod(string $period): void
    {
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) !== 1) {
            throw new PermissionException('Period must look like 2026-12.');
        }
    }

    /** What really happened in the month: customers joined, customers active now, or money collected (net of refunds). */
    private function actual(string $metric, int $branchId, string $period): int
    {
        $db = DB::connection('tenant');
        $from = $period.'-01';
        $to = date('Y-m-d', (int) strtotime($from.' +1 month'));

        if ($metric === 'collection_minor') {
            $q = $db->table('payments')->where('status', 'completed')->where('business_date', '>=', $from)->where('business_date', '<', $to);
            if ($branchId !== 0) {
                $q->whereIn('customer_id', $db->table('customers')->where('branch_id', $branchId)->select('id'));
            }

            return max(0, (int) $q->sum('amount_minor') - (int) (clone $q)->sum('refunded_minor'));
        }

        $q = $db->table('customers');
        if ($branchId !== 0) {
            $q->where('branch_id', $branchId);
        }

        return match ($metric) {
            'new_customers' => (int) $q->where('joined_at', '>=', $from)->where('joined_at', '<', $to)->count(),
            'active_customers' => (int) $q->where('status', 'active')->where('joined_at', '<', $to)->count(),
            default => 0,
        };
    }

    /**
     * Pace of a month: how much should be done by today, where the month will end at this speed, and a plain status.
     *
     * @return array{percent: int, expected: int, projected: int, status: string, days_left: int}
     */
    private function pace(string $period, int $target, int $actual): array
    {
        $today = CarbonImmutable::instance($this->clock->now())->setTimezone(BusinessClock::TIMEZONE)->startOfDay();
        $first = CarbonImmutable::createFromFormat('!Y-m', $period, BusinessClock::TIMEZONE) ?: $today;
        $days = $first->daysInMonth;
        $elapsed = $today < $first ? 0 : ($today >= $first->addMonth() ? $days : (int) $first->diffInDays($today) + 1);
        $expected = intdiv($target * $elapsed, $days);
        $projected = $elapsed === 0 ? 0 : intdiv($actual * $days, $elapsed);
        $ended = $elapsed === $days && $today >= $first->addMonth();

        $status = match (true) {
            $target > 0 && $actual >= $target => 'achieved',
            $elapsed === 0 => 'upcoming',
            $ended => 'missed',
            $actual >= $expected => 'on_track',
            default => 'behind',
        };

        return [
            'percent' => $target > 0 ? (int) min(100, intdiv($actual * 100, $target)) : 0,
            'expected' => $expected, 'projected' => $projected, 'status' => $status,
            'days_left' => max(0, $days - $elapsed),
        ];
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
