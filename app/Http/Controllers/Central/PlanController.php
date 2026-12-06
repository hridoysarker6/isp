<?php

declare(strict_types=1);

namespace App\Http\Controllers\Central;

use App\Domain\Platform\PlatformAudit;
use App\Domain\Saas\SaasPlan;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** The plans we sell. Changing a plan never rewrites what an ISP already paid. */
class PlanController extends Controller
{
    public function index(Request $request): Response
    {
        $this->allow($request);
        $counts = DB::connection('central')->table('saas_subscriptions')->selectRaw('plan_id, COUNT(*) as n')->groupBy('plan_id')->pluck('n', 'plan_id');

        return Inertia::render('central/Plans', [
            'plans' => SaasPlan::query()->orderBy('price_minor')->get()->map(fn (SaasPlan $p): array => [
                'id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'price_minor' => (int) $p->price_minor, 'billing_period' => $p->billing_period,
                'included_customers' => (int) $p->included_customers, 'extra_customer_price_minor' => (int) $p->extra_customer_price_minor,
                'limits' => $p->limits ?? [], 'is_active' => (bool) $p->is_active, 'subscribers' => (int) ($counts[$p->id] ?? 0),
            ])->all(),
        ]);
    }

    public function store(Request $request, PlatformAudit $audit): RedirectResponse
    {
        $this->allow($request);
        $data = $this->validated($request, null);
        $plan = SaasPlan::query()->create($data);
        $audit->record((int) $request->user('platform')?->getAuthIdentifier(), 'saas.plan_create', 'allowed', null, ['code' => $plan->code], $request->ip());

        return back();
    }

    public function update(Request $request, PlatformAudit $audit, int $plan): RedirectResponse
    {
        $this->allow($request);
        $p = SaasPlan::query()->findOrFail($plan);
        $data = $this->validated($request, $p->id);
        unset($data['code']); // a plan's code is its identity: subscriptions and reports point at it
        $p->forceFill($data)->save();
        $audit->record((int) $request->user('platform')?->getAuthIdentifier(), 'saas.plan_update', 'allowed', null, ['code' => $p->code], $request->ip());

        return back();
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?int $ignore): array
    {
        $v = $request->validate([
            'code' => ['required', 'string', 'max:40', 'regex:/^[a-z0-9_-]+$/', Rule::unique('central.saas_plans', 'code')->ignore($ignore)],
            'name' => ['required', 'string', 'max:80'],
            'price_minor' => ['required', 'integer', 'min:0'],
            'billing_period' => ['required', Rule::in(['monthly', 'yearly'])],
            'included_customers' => ['required', 'integer', 'min:0'],
            'extra_customer_price_minor' => ['required', 'integer', 'min:0'],
            'limits.staff' => ['nullable', 'integer', 'min:0'],
            'limits.routers' => ['nullable', 'integer', 'min:0'],
            'limits.sms' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['boolean'],
        ]);
        $v['limits'] = array_map('intval', array_filter($v['limits'] ?? [], fn ($x) => $x !== null && $x !== ''));
        $v['is_active'] = (bool) ($v['is_active'] ?? true);

        return $v;
    }

    private function allow(Request $request): void
    {
        abort_unless($request->user('platform')?->can('saas.manage') === true, 403);
    }
}
