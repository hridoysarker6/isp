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

/** The first page our own staff see: how many ISPs, what they pay, who needs a nudge, and whether anything is stuck. */
class DashboardController extends Controller
{
    public function __construct(private readonly ClockInterface $clock) {}

    public function index(Request $request): Response
    {
        abort_unless($request->user('platform')?->can('tenants.view') === true, 403);
        $db = DB::connection('central');
        $today = CarbonImmutable::instance($this->clock->now())->startOfDay();

        $tenantsByStatus = $db->table('tenants')->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all();
        $subsByStatus = $db->table('saas_subscriptions')->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all();

        // Money in minor units, integer maths only: a yearly plan counts as a twelfth of its price each month.
        $mrr = (int) $db->table('saas_subscriptions')->join('saas_plans', 'saas_plans.id', '=', 'saas_subscriptions.plan_id')
            ->where('saas_subscriptions.status', 'active')
            ->selectRaw("COALESCE(SUM(CASE WHEN saas_plans.billing_period = 'yearly' THEN saas_plans.price_minor DIV 12 ELSE saas_plans.price_minor END), 0) as mrr")->value('mrr');

        // The newest usage snapshot of every ISP.
        $latest = $db->table('saas_usage_snapshots as s')
            ->joinSub($db->table('saas_usage_snapshots')->selectRaw('tenant_id, MAX(snap_date) as d')->groupBy('tenant_id'), 'l', fn ($j) => $j->on('l.tenant_id', '=', 's.tenant_id')->on('l.d', '=', 's.snap_date'))
            ->selectRaw('COALESCE(SUM(s.active_customers),0) as active, COALESCE(SUM(s.total_customers),0) as total, COALESCE(SUM(s.sms_sent),0) as sms, COALESCE(SUM(s.routers),0) as routers, COALESCE(SUM(s.staff_users),0) as staff')->first();

        $trend = $db->table('saas_usage_snapshots')->where('snap_date', '>=', $today->subDays(29)->toDateString())
            ->selectRaw('snap_date, SUM(active_customers) as customers, SUM(sms_sent) as sms')->groupBy('snap_date')->orderBy('snap_date')->get()
            ->map(fn ($r) => ['date' => (string) $r->snap_date, 'customers' => (int) $r->customers, 'sms' => (int) $r->sms])->all();

        $attention = $db->table('saas_subscriptions')->join('tenants', 'tenants.id', '=', 'saas_subscriptions.tenant_id')
            ->join('saas_plans', 'saas_plans.id', '=', 'saas_subscriptions.plan_id')
            ->where(fn ($q) => $q->whereIn('saas_subscriptions.status', ['past_due', 'readonly'])
                ->orWhere(fn ($w) => $w->whereIn('saas_subscriptions.status', ['trialing', 'active'])->where('saas_subscriptions.current_period_end', '<=', $today->addDays(7)->toDateString())))
            ->orderBy('saas_subscriptions.current_period_end')->limit(12)
            ->get(['tenants.id', 'tenants.name', 'saas_plans.name as plan', 'saas_subscriptions.status', 'saas_subscriptions.current_period_end as period_end'])->all();

        $staleSnapshots = (int) $db->table('tenants')->whereIn('status', ['active', 'trial'])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('saas_usage_snapshots')->whereColumn('saas_usage_snapshots.tenant_id', 'tenants.id')->where('snap_date', '>=', $today->subDay()->toDateString()))->count();

        return Inertia::render('central/Dashboard', [
            'tenants' => ['total' => array_sum($tenantsByStatus), 'by_status' => $tenantsByStatus],
            'subscriptions' => $subsByStatus,
            'mrr_minor' => $mrr,
            'usage' => ['active_customers' => (int) ($latest->active ?? 0), 'total_customers' => (int) ($latest->total ?? 0), 'sms_sent' => (int) ($latest->sms ?? 0), 'routers' => (int) ($latest->routers ?? 0), 'staff' => (int) ($latest->staff ?? 0)],
            'trend' => $trend,
            'attention' => $attention,
            'applications' => [
                'pending' => $db->table('tenant_applications')->where('status', 'pending_review')->count(),
                'failed' => $db->table('tenant_applications')->where('status', 'failed')->count(),
                'recent' => $db->table('tenant_applications')->orderByDesc('id')->limit(5)->get(['id', 'isp_name', 'owner_name', 'status', 'created_at'])->all(),
            ],
            'health' => [
                'failed_jobs' => $this->failedJobs(),
                'stale_snapshots' => $staleSnapshots,
                'tenants_without_subscription' => (int) $db->table('tenants')->whereIn('status', ['active', 'trial', 'readonly'])->whereNotExists(fn ($q) => $q->selectRaw('1')->from('saas_subscriptions')->whereColumn('saas_subscriptions.tenant_id', 'tenants.id'))->count(),
            ],
            'activity' => $db->table('platform_audit_logs')->leftJoin('platform_users', 'platform_users.id', '=', 'platform_audit_logs.platform_user_id')
                ->orderByDesc('platform_audit_logs.id')->limit(8)->get(['platform_audit_logs.action', 'platform_audit_logs.result', 'platform_audit_logs.created_at', 'platform_users.name as who'])->all(),
            'can' => ['plans' => $request->user('platform')->can('saas.manage'), 'audit' => $request->user('platform')->can('platform.audit')],
        ]);
    }

    private function failedJobs(): int
    {
        $conn = DB::connection((string) config('queue.failed.database', config('database.default')));

        return $conn->getSchemaBuilder()->hasTable('failed_jobs') ? (int) $conn->table('failed_jobs')->count() : 0;
    }
}
