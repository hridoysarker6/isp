<?php

declare(strict_types=1);

namespace App\Http\Controllers\Central;

use App\Domain\Platform\ImpersonationService;
use App\Domain\Platform\LifecycleException;
use App\Domain\Platform\PlatformAudit;
use App\Domain\Platform\PlatformUser;
use App\Domain\Platform\TenantLifecycle;
use App\Domain\Platform\TenantPurge;
use App\Domain\Saas\SaasPlan;
use App\Domain\Saas\SaasSubscription;
use App\Domain\Saas\SubscriptionService;
use App\Domain\Saas\UsageAlerts;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantDomain;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class TenantController extends Controller
{
    private const METHODS = ['cash', 'bank', 'bkash', 'nagad', 'other'];

    public function index(Request $request): Response
    {
        $this->allow($request, 'tenants.view');

        return Inertia::render('central/Tenants', [
            'tenants' => DB::connection('central')->table('tenants')
                ->leftJoin('saas_subscriptions', 'saas_subscriptions.tenant_id', '=', 'tenants.id')
                ->leftJoin('saas_plans', 'saas_plans.id', '=', 'saas_subscriptions.plan_id')
                ->orderBy('tenants.name')
                ->get(['tenants.id', 'tenants.name', 'tenants.slug', 'tenants.status', 'tenants.operating_mode', 'saas_plans.name as plan', 'saas_subscriptions.status as subscription', 'saas_subscriptions.current_period_end as period_end'])
                ->all(),
        ]);
    }

    public function show(Request $request, int $tenant): Response
    {
        $this->allow($request, 'tenants.view');
        $t = Tenant::query()->findOrFail($tenant);
        $db = DB::connection('central');

        return Inertia::render('central/TenantShow', [
            'tenant' => ['id' => $t->id, 'name' => $t->name, 'slug' => $t->slug, 'status' => $t->status, 'mode' => $t->operating_mode,
                'suspended_at' => $t->suspended_at, 'suspended_reason' => $t->suspended_reason, 'terminated_reason' => $t->terminated_reason],
            'subscription' => $db->table('saas_subscriptions')->join('saas_plans', 'saas_plans.id', '=', 'saas_subscriptions.plan_id')
                ->where('tenant_id', $t->id)->first(['saas_plans.name as plan', 'saas_plans.price_minor', 'saas_plans.billing_period', 'saas_subscriptions.status', 'saas_subscriptions.current_period_end as period_end', 'saas_subscriptions.grace_until']),
            'payments' => $db->table('saas_payments')->leftJoin('platform_users', 'platform_users.id', '=', 'saas_payments.recorded_by')->leftJoin('saas_plans', 'saas_plans.id', '=', 'saas_payments.plan_id')
                ->where('saas_payments.tenant_id', $t->id)->orderByDesc('saas_payments.id')->limit(24)
                ->get(['saas_payments.id', 'saas_payments.amount_minor', 'saas_payments.method', 'saas_payments.reference', 'saas_payments.period_start', 'saas_payments.period_end', 'saas_payments.note', 'saas_payments.created_at', 'saas_plans.name as plan', 'platform_users.name as who'])->all(),
            'usage' => $db->table('saas_usage_snapshots')->where('tenant_id', $t->id)->orderByDesc('snap_date')->limit(7)->get(['snap_date', 'staff_users', 'active_customers', 'sms_sent', 'routers'])->all(),
            'meters' => app(UsageAlerts::class)->forTenant($t->id),
            'retention' => $this->retention($t),
            'audit' => $db->table('platform_audit_logs')->leftJoin('platform_users', 'platform_users.id', '=', 'platform_audit_logs.platform_user_id')
                ->where('tenant_id', $t->id)->orderByDesc('platform_audit_logs.id')->limit(20)->get(['platform_audit_logs.action', 'platform_audit_logs.result', 'platform_audit_logs.created_at', 'platform_users.name as who'])->all(),
            'plans' => SaasPlan::query()->where('is_active', true)->orderBy('price_minor')->get(['id', 'name'])->all(),
            'can' => ['impersonate' => $request->user('platform')?->can('impersonate') ?? false, 'billing' => $request->user('platform')?->can('saas.manage') ?? false, 'manage' => $request->user('platform')?->can('tenants.manage') ?? false],
        ]);
    }

    /** Writes down a payment from the ISP and moves the paid-until date. Leave the date out and it adds whole billing periods. */
    public function markPaid(Request $request, SubscriptionService $subs, PlatformAudit $audit, int $tenant): RedirectResponse
    {
        $this->allow($request, 'saas.manage');
        $data = $request->validate([
            'until' => ['nullable', 'date', 'after:today'],
            'periods' => ['nullable', 'integer', 'min:1', 'max:24'],
            'amount_minor' => ['nullable', 'integer', 'min:0'],
            'method' => ['nullable', Rule::in(self::METHODS)],
            'reference' => ['nullable', 'string', 'max:80'],
            'note' => ['nullable', 'string', 'max:160'],
        ]);
        $sub = SaasSubscription::query()->where('tenant_id', $tenant)->firstOrFail();
        $periods = (int) ($data['periods'] ?? 1);
        $amount = isset($data['amount_minor']) ? (int) $data['amount_minor'] : (int) SaasPlan::query()->whereKey($sub->plan_id)->value('price_minor') * $periods;
        $by = (int) $request->user('platform')?->getAuthIdentifier();
        $done = $subs->recordPayment($sub, $amount, (string) ($data['method'] ?? 'cash'), $data['reference'] ?? null, $periods, $by, $data['note'] ?? null, isset($data['until']) ? CarbonImmutable::parse($data['until']) : null);
        $audit->record($by, 'saas.payment', 'allowed', $tenant, ['amount_minor' => $amount, 'until' => $done['period_end']], $request->ip());

        return back();
    }

    /** More days without a payment: a longer trial, or a courtesy while a transfer clears. */
    public function extend(Request $request, SubscriptionService $subs, PlatformAudit $audit, int $tenant): RedirectResponse
    {
        $this->allow($request, 'saas.manage');
        $data = $request->validate(['days' => ['required', 'integer', 'min:1', 'max:90'], 'note' => ['nullable', 'string', 'max:160']]);
        $until = $subs->grantDays(SaasSubscription::query()->where('tenant_id', $tenant)->firstOrFail(), (int) $data['days']);
        $audit->record((int) $request->user('platform')?->getAuthIdentifier(), 'saas.extend', 'allowed', $tenant, ['days' => (int) $data['days'], 'until' => $until, 'note' => $data['note'] ?? null], $request->ip());

        return back();
    }

    public function changePlan(Request $request, SubscriptionService $subs, PlatformAudit $audit, int $tenant): RedirectResponse
    {
        $this->allow($request, 'saas.manage');
        $data = $request->validate(['plan_id' => ['required', 'integer', 'exists:central.saas_plans,id']]);
        $plan = SaasPlan::query()->where('is_active', true)->findOrFail((int) $data['plan_id']);
        $subs->changePlan(SaasSubscription::query()->where('tenant_id', $tenant)->firstOrFail(), $plan);
        $audit->record((int) $request->user('platform')?->getAuthIdentifier(), 'saas.change_plan', 'allowed', $tenant, ['plan' => $plan->code], $request->ip());

        return back();
    }

    public function cancel(Request $request, SubscriptionService $subs, PlatformAudit $audit, int $tenant): RedirectResponse
    {
        $this->allow($request, 'saas.manage');
        $subs->cancel(SaasSubscription::query()->where('tenant_id', $tenant)->firstOrFail());
        $audit->record((int) $request->user('platform')?->getAuthIdentifier(), 'saas.cancel', 'allowed', $tenant, [], $request->ip());

        return back();
    }

    public function impersonate(Request $request, ImpersonationService $service, int $tenant): HttpResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
            'ticket_ref' => ['nullable', 'string', 'max:60'],
            'owner_consent' => ['boolean'],
        ]);
        $actor = $request->user('platform');
        assert($actor instanceof PlatformUser);
        $t = Tenant::query()->findOrFail($tenant);

        $token = $service->start($actor, $t, $data['reason'], $data['ticket_ref'] ?? null, (bool) ($data['owner_consent'] ?? false), $request->ip());

        $domain = TenantDomain::query()->where('tenant_id', $t->id)->orderByDesc('is_primary')->firstOrFail()->domain;
        $port = in_array($request->getPort(), [80, 443], true) ? '' : ':'.$request->getPort();

        return Inertia::location($request->getScheme().'://'.$domain.$port.'/impersonate/'.$token);
    }

    public function suspend(Request $request, TenantLifecycle $life, int $tenant): RedirectResponse
    {
        $this->allow($request, 'tenants.manage');
        $d = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        return $this->lifecycle(fn () => $life->suspend((int) $request->user('platform')?->getAuthIdentifier(), $tenant, $d['reason'], $request->ip()), 'The ISP is suspended. Its staff and customers\' pages are closed; the data is kept.');
    }

    public function resume(Request $request, TenantLifecycle $life, int $tenant): RedirectResponse
    {
        $this->allow($request, 'tenants.manage');

        return $this->lifecycle(fn () => $life->resume((int) $request->user('platform')?->getAuthIdentifier(), $tenant, $request->ip()), 'The ISP is open again.');
    }

    public function terminate(Request $request, TenantLifecycle $life, int $tenant): RedirectResponse
    {
        $this->allow($request, 'tenants.manage');
        $d = $request->validate(['reason' => ['required', 'string', 'max:255'], 'confirm_slug' => ['required', 'string', 'max:80']]);

        return $this->lifecycle(fn () => $life->terminate((int) $request->user('platform')?->getAuthIdentifier(), $tenant, $d['reason'], $d['confirm_slug'], $request->ip()), 'The account is closed. The data is kept for the retention period.');
    }

    /** Irreversible: deletes a closed ISP's database, files and keys once its retention period is over. */
    public function purge(Request $request, TenantPurge $purge, int $tenant): RedirectResponse
    {
        $this->allow($request, 'tenants.manage');
        $d = $request->validate(['confirm_slug' => ['required', 'string', 'max:80']]);

        return $this->lifecycle(fn () => $purge->purge((int) $request->user('platform')?->getAuthIdentifier(), $tenant, $d['confirm_slug'], $request->ip()), 'The ISP\'s data is deleted for good.');
    }

    private function lifecycle(\Closure $do, string $ok): RedirectResponse
    {
        try {
            $do();
        } catch (LifecycleException $e) {
            return back()->withErrors(['lifecycle' => $e->getMessage()]);
        }

        return back()->with('status', $ok);
    }

    /** @return array{eligible_on: string, due: bool, purged_at: string|null}|null  only for a closed account */
    private function retention(Tenant $t): ?array
    {
        $purge = app(TenantPurge::class);
        $on = $purge->eligibleOn($t);

        return $on === null ? null : ['eligible_on' => $on->toDateString(), 'due' => $purge->isDue($t), 'purged_at' => $t->getAttribute('purged_at') === null ? null : (string) $t->getAttribute('purged_at')];
    }

    private function allow(Request $request, string $permission): void
    {
        abort_unless($request->user('platform')?->can($permission) === true, 403);
    }
}
