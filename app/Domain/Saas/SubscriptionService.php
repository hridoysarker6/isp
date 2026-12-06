<?php

declare(strict_types=1);

namespace App\Domain\Saas;

use App\Domain\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

/**
 * Trial → active → past due → read-only, and back to active on payment. Read-only only
 * limits the ISP's staff; end-customers' lines are never touched by this (docs/09 §৩).
 */
final class SubscriptionService
{
    public function __construct(private readonly ClockInterface $clock) {}

    public function start(Tenant $tenant, SaasPlan $plan, ?int $trialDays = null): SaasSubscription
    {
        $today = $this->today();
        $days = $trialDays ?? (int) config('saas.trial_days');

        return DB::connection('central')->transaction(function () use ($tenant, $plan, $today, $days): SaasSubscription {
            $sub = SaasSubscription::query()->updateOrCreate(['tenant_id' => $tenant->id], [
                'plan_id' => $plan->id, 'status' => 'trialing',
                'current_period_start' => $today->toDateString(), 'current_period_end' => $today->addDays($days)->toDateString(),
                'grace_until' => null, 'readonly_since' => null, 'canceled_at' => null,
            ]);
            $tenant->forceFill(['status' => 'trial', 'trial_ends_at' => $today->addDays($days)])->save();

            return $sub;
        });
    }

    /** A payment arrived: the ISP is active until $periodEnd, fully writable again. */
    public function markPaid(SaasSubscription $sub, CarbonImmutable $periodEnd): void
    {
        DB::connection('central')->transaction(function () use ($sub, $periodEnd): void {
            $sub->forceFill([
                'status' => 'active', 'current_period_start' => $this->today()->toDateString(),
                'current_period_end' => $periodEnd->toDateString(), 'grace_until' => null, 'readonly_since' => null,
            ])->save();
            Tenant::query()->whereKey($sub->tenant_id)->update(['status' => 'active']);
        });
    }

    public function changePlan(SaasSubscription $sub, SaasPlan $plan): void
    {
        $sub->forceFill(['plan_id' => $plan->id])->save();
    }

    public function cancel(SaasSubscription $sub): void
    {
        $sub->forceFill(['status' => 'canceled', 'canceled_at' => $this->clock->now()])->save();
        Tenant::query()->whereKey($sub->tenant_id)->update(['status' => 'readonly']);
    }

    /** Moves one subscription forward by the calendar. Returns its status afterwards. */
    public function evaluate(SaasSubscription $sub): string
    {
        $today = $this->today();
        $grace = (int) config('saas.grace_days');

        if (in_array($sub->status, ['trialing', 'active'], true) && $sub->current_period_end->lt($today)) {
            $sub->forceFill(['status' => 'past_due', 'grace_until' => $sub->current_period_end->addDays($grace)->toDateString()])->save();
        }
        if ($sub->status === 'past_due' && $sub->grace_until !== null && $sub->grace_until->lt($today)) {
            DB::connection('central')->transaction(function () use ($sub): void {
                $sub->forceFill(['status' => 'readonly', 'readonly_since' => $this->clock->now()])->save();
                Tenant::query()->whereKey($sub->tenant_id)->update(['status' => 'readonly']);
            });
        }

        return $sub->status;
    }

    public function evaluateAll(): int
    {
        $n = 0;
        SaasSubscription::query()->whereIn('status', ['trialing', 'active', 'past_due'])->each(function (SaasSubscription $s) use (&$n): void {
            $before = $s->status;
            if ($this->evaluate($s) !== $before) {
                $n++;
            }
        });

        return $n;
    }

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->startOfDay();
    }
}
