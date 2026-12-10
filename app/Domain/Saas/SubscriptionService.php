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
            Tenant::query()->whereKey($sub->tenant_id)->whereNotIn('status', ['suspended', 'terminated'])->update(['status' => 'active']);
        });
    }

    /**
     * An ISP paid us. The new period starts where the paid time ends (or today, if it already ran out), so paying
     * early never loses days and paying late never gives free ones. Writes the payment down and moves the date.
     *
     * @return array{period_start: string, period_end: string}
     */
    public function recordPayment(SaasSubscription $sub, int $amountMinor, string $method, ?string $reference, int $periods, ?int $byUserId, ?string $note = null, ?CarbonImmutable $until = null): array
    {
        $plan = SaasPlan::query()->findOrFail($sub->plan_id);
        $today = $this->today();
        $current = CarbonImmutable::instance($sub->current_period_end)->startOfDay();
        $start = in_array($sub->status, ['trialing', 'active'], true) && $current->gte($today) ? $current : $today;
        $end = $until ?? ($plan->billing_period === 'yearly' ? $start->addYears($periods) : $start->addMonthsNoOverflow($periods));

        DB::connection('central')->transaction(function () use ($sub, $plan, $amountMinor, $method, $reference, $byUserId, $note, $start, $end): void {
            $this->markPaid($sub, $end);
            DB::connection('central')->table('saas_payments')->insert([
                'tenant_id' => $sub->tenant_id, 'plan_id' => $plan->id, 'amount_minor' => $amountMinor, 'method' => $method, 'reference' => $reference,
                'period_start' => $start->toDateString(), 'period_end' => $end->toDateString(), 'note' => $note, 'recorded_by' => $byUserId,
                'created_at' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            ]);
        });

        return ['period_start' => $start->toDateString(), 'period_end' => $end->toDateString()];
    }

    /**
     * Gives an ISP more days without a payment (a longer trial, a courtesy while a transfer clears). An ISP that has
     * never paid stays on trial; one that has paid stays active. Works on a lapsed or cancelled one too.
     */
    public function grantDays(SaasSubscription $sub, int $days): string
    {
        $today = $this->today();
        $current = CarbonImmutable::instance($sub->current_period_end)->startOfDay();
        $end = ($current->gte($today) && in_array($sub->status, ['trialing', 'active'], true) ? $current : $today)->addDays($days);
        $paidBefore = DB::connection('central')->table('saas_payments')->where('tenant_id', $sub->tenant_id)->exists();
        $status = $paidBefore ? 'active' : 'trialing';

        DB::connection('central')->transaction(function () use ($sub, $end, $status): void {
            $sub->forceFill(['status' => $status, 'current_period_end' => $end->toDateString(), 'grace_until' => null, 'readonly_since' => null, 'canceled_at' => null])->save();
            Tenant::query()->whereKey($sub->tenant_id)->whereNotIn('status', ['suspended', 'terminated'])->update(['status' => $status === 'active' ? 'active' : 'trial']);
        });

        return $end->toDateString();
    }

    public function changePlan(SaasSubscription $sub, SaasPlan $plan): void
    {
        $sub->forceFill(['plan_id' => $plan->id])->save();
    }

    public function cancel(SaasSubscription $sub): void
    {
        $sub->forceFill(['status' => 'canceled', 'canceled_at' => $this->clock->now()])->save();
        Tenant::query()->whereKey($sub->tenant_id)->whereNotIn('status', ['suspended', 'terminated'])->update(['status' => 'readonly']);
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
                Tenant::query()->whereKey($sub->tenant_id)->whereNotIn('status', ['suspended', 'terminated'])->update(['status' => 'readonly']);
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
