<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Accounting\Investments;
use App\Domain\Billing\BusinessClock;
use App\Domain\Permissions\PermissionResolver;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class InvestmentController extends Controller
{
    use ResolvesActor;

    public function __construct(private readonly Investments $investments, private readonly BusinessClock $clock) {}

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);
        $status = (string) $request->query('status', '');
        $type = (string) $request->query('type', '');
        $zone = (int) $request->query('zone', 0);
        $db = DB::connection('tenant');
        $canReport = app(PermissionResolver::class)->check($actor, 'reports.financial', readOnly: true)->allowed();

        return Inertia::render('admin/Investments', [
            'list' => $this->investments->list($actor, $status === '' ? null : $status, $type === '' ? null : $type, $zone > 0 ? $zone : null),
            'summary' => $canReport ? $this->investments->summary($actor) : null,
            'types' => Investments::TYPES,
            'accounts' => $db->table('money_accounts')->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name'])->map(fn ($r): array => (array) $r)->all(),
            'zones' => $db->table('zones')->where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($r): array => (array) $r)->all(),
            'pops' => $db->table('pops')->where('is_active', true)->orderBy('name')->get(['id', 'zone_id', 'name'])->map(fn ($r): array => (array) $r)->all(),
            'routers' => $db->table('routers')->orderBy('name')->get(['id', 'pop_id', 'name'])->map(fn ($r): array => (array) $r)->all(),
            'filters' => ['status' => $status, 'type' => $type, 'zone' => $zone],
            'today' => $this->clock->today()->toDateString(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'asset_type' => ['required', 'string', 'max:16'], 'name' => ['required', 'string', 'max:120'], 'quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:99999999'], 'money_account_id' => ['required', 'integer'], 'purchase_date' => ['required', 'date_format:Y-m-d'],
            'supplier' => ['nullable', 'string', 'max:120'], 'zone_id' => ['nullable', 'integer'], 'pop_id' => ['nullable', 'integer'], 'router_id' => ['nullable', 'integer'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $r = $this->investments->create($this->actor($request), $d['asset_type'], $d['name'], (int) $d['quantity'], (int) round(((float) $d['amount']) * 100), (int) $d['money_account_id'],
            $d['purchase_date'], $d['supplier'] ?? null, isset($d['zone_id']) ? (int) $d['zone_id'] : null, isset($d['pop_id']) ? (int) $d['pop_id'] : null,
            isset($d['router_id']) ? (int) $d['router_id'] : null, $d['note'] ?? null);

        return back()->with('status', $r['status'] === 'approved' ? 'The purchase is recorded.' : 'The purchase is waiting for approval.');
    }

    public function approve(Request $request, int $investment): RedirectResponse
    {
        $d = $request->validate(['note' => ['nullable', 'string', 'max:255']]);
        $this->investments->approve($this->actor($request), $investment, $d['note'] ?? null);

        return back()->with('status', 'The purchase is approved and recorded.');
    }

    public function reject(Request $request, int $investment): RedirectResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $this->investments->reject($this->actor($request), $investment, $d['reason']);

        return back()->with('status', 'The purchase was rejected.');
    }

    public function void(Request $request, int $investment): RedirectResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $this->investments->void($this->actor($request), $investment, $d['reason']);

        return back()->with('status', 'The purchase was cancelled.');
    }
}
