<?php

declare(strict_types=1);

namespace App\Http\Controllers\Central;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Psr\Clock\ClockInterface;

/** Every ISP's subscription in one list, so the ones that need a nudge are easy to find, plus what came in lately. */
class SubscriptionController extends Controller
{
    private const STATUSES = ['trialing', 'active', 'past_due', 'readonly', 'canceled'];

    public function __construct(private readonly ClockInterface $clock) {}

    public function index(Request $request): Response
    {
        abort_unless($request->user('platform')?->can('tenants.view') === true, 403);
        $db = DB::connection('central');
        $today = CarbonImmutable::instance($this->clock->now())->startOfDay();
        $filter = in_array($request->query('status'), self::STATUSES, true) ? (string) $request->query('status') : null;

        $rows = $db->table('saas_subscriptions')->join('tenants', 'tenants.id', '=', 'saas_subscriptions.tenant_id')->join('saas_plans', 'saas_plans.id', '=', 'saas_subscriptions.plan_id')
            ->when($filter !== null, fn ($q) => $q->where('saas_subscriptions.status', $filter))
            ->orderBy('saas_subscriptions.current_period_end')->limit(300)
            ->get(['tenants.id', 'tenants.name', 'saas_plans.name as plan', 'saas_plans.price_minor', 'saas_plans.billing_period', 'saas_subscriptions.status', 'saas_subscriptions.current_period_end as period_end', 'saas_subscriptions.grace_until'])
            ->map(fn ($r): array => [
                'id' => (int) $r->id, 'name' => $r->name, 'plan' => $r->plan, 'price_minor' => (int) $r->price_minor, 'billing_period' => $r->billing_period, 'status' => $r->status,
                'period_end' => (string) $r->period_end, 'grace_until' => $r->grace_until === null ? null : (string) $r->grace_until,
                'days_left' => (int) $today->diffInDays(CarbonImmutable::parse((string) $r->period_end)->startOfDay(), false),
            ])->all();

        return Inertia::render('central/Subscriptions', [
            'filter' => $filter,
            'counts' => array_map('intval', $db->table('saas_subscriptions')->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status')->all()),
            'rows' => $rows,
            'received' => [
                'month_minor' => (int) $db->table('saas_payments')->where('created_at', '>=', $today->startOfMonth()->toDateTimeString())->sum('amount_minor'),
                'recent' => $db->table('saas_payments')->join('tenants', 'tenants.id', '=', 'saas_payments.tenant_id')->leftJoin('platform_users', 'platform_users.id', '=', 'saas_payments.recorded_by')
                    ->orderByDesc('saas_payments.id')->limit(15)
                    ->get(['saas_payments.id', 'tenants.id as tenant_id', 'tenants.name as tenant', 'saas_payments.amount_minor', 'saas_payments.method', 'saas_payments.reference', 'saas_payments.period_end', 'saas_payments.created_at', 'platform_users.name as who'])->all(),
            ],
        ]);
    }
}
