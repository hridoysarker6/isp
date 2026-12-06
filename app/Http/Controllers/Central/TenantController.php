<?php

declare(strict_types=1);

namespace App\Http\Controllers\Central;

use App\Domain\Platform\ImpersonationService;
use App\Domain\Platform\PlatformAudit;
use App\Domain\Platform\PlatformUser;
use App\Domain\Saas\SaasPlan;
use App\Domain\Saas\SaasSubscription;
use App\Domain\Saas\SubscriptionService;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantDomain;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class TenantController extends Controller
{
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
            'tenant' => ['id' => $t->id, 'name' => $t->name, 'slug' => $t->slug, 'status' => $t->status, 'mode' => $t->operating_mode],
            'subscription' => $db->table('saas_subscriptions')->join('saas_plans', 'saas_plans.id', '=', 'saas_subscriptions.plan_id')
                ->where('tenant_id', $t->id)->first(['saas_plans.name as plan', 'saas_subscriptions.status', 'saas_subscriptions.current_period_end as period_end', 'saas_subscriptions.grace_until']),
            'usage' => $db->table('saas_usage_snapshots')->where('tenant_id', $t->id)->orderByDesc('snap_date')->limit(7)->get(['snap_date', 'staff_users', 'active_customers', 'sms_sent', 'routers'])->all(),
            'audit' => $db->table('platform_audit_logs')->leftJoin('platform_users', 'platform_users.id', '=', 'platform_audit_logs.platform_user_id')
                ->where('tenant_id', $t->id)->orderByDesc('platform_audit_logs.id')->limit(20)->get(['platform_audit_logs.action', 'platform_audit_logs.result', 'platform_audit_logs.created_at', 'platform_users.name as who'])->all(),
            'plans' => SaasPlan::query()->where('is_active', true)->orderBy('price_minor')->get(['id', 'name'])->all(),
            'can' => ['impersonate' => $request->user('platform')?->can('impersonate') ?? false, 'billing' => $request->user('platform')?->can('saas.manage') ?? false],
        ]);
    }

    public function markPaid(Request $request, SubscriptionService $subs, PlatformAudit $audit, int $tenant): RedirectResponse
    {
        $this->allow($request, 'saas.manage');
        $data = $request->validate(['until' => ['required', 'date', 'after:today']]);
        $sub = SaasSubscription::query()->where('tenant_id', $tenant)->firstOrFail();
        $subs->markPaid($sub, CarbonImmutable::parse($data['until']));
        $audit->record((int) $request->user('platform')?->getAuthIdentifier(), 'saas.mark_paid', 'allowed', $tenant, ['until' => $data['until']], $request->ip());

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

    private function allow(Request $request, string $permission): void
    {
        abort_unless($request->user('platform')?->can($permission) === true, 403);
    }
}
