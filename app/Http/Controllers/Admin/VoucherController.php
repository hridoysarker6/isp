<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Hotspot\Vouchers;
use App\Domain\Permissions\PermissionResolver;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class VoucherController extends Controller
{
    use ResolvesActor;

    public function __construct(private readonly Vouchers $vouchers, private readonly PermissionResolver $resolver) {}

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);
        $db = DB::connection('tenant');
        $status = (string) $request->query('status', '');
        $plan = (int) $request->query('plan', 0);
        $batch = (int) $request->query('batch', 0);
        $manage = $this->resolver->check($actor, 'vouchers.manage', readOnly: true)->allowed();

        return Inertia::render('admin/Vouchers', [
            'plans' => $this->vouchers->plans($actor),
            'vouchers' => $this->vouchers->list($actor, $status === '' ? null : $status, $plan > 0 ? $plan : null),
            'codes' => $manage && $batch > 0 ? $this->vouchers->batchCodes($actor, $batch) : [],
            'sold' => $request->session()->get('voucher'),
            'accounts' => $db->table('money_accounts')->where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($r): array => (array) $r)->all(),
            'routers' => $db->table('routers')->where('type', 'mikrotik')->orderBy('name')->get(['id', 'name'])->map(fn ($r): array => (array) $r)->all(),
            'can' => ['manage' => $manage, 'sell' => $this->resolver->check($actor, 'vouchers.sell', readOnly: true)->allowed()],
            'filters' => ['status' => $status, 'plan' => $plan],
        ]);
    }

    public function storePlan(Request $request): RedirectResponse
    {
        $d = $request->validate(['name' => ['required', 'string', 'max:80'], 'price' => ['required', 'numeric', 'min:1', 'max:100000'], 'uptime_minutes' => ['required', 'integer', 'min:1', 'max:525600'],
            'data_mb' => ['nullable', 'integer', 'min:1', 'max:10000000'], 'profile' => ['nullable', 'string', 'max:60']]);
        $this->vouchers->createPlan($this->actor($request), $d['name'], (int) round(((float) $d['price']) * 100), (int) $d['uptime_minutes'], isset($d['data_mb']) ? (int) $d['data_mb'] : null, (string) ($d['profile'] ?? 'default'));

        return back()->with('status', 'The plan is added.');
    }

    public function planActive(Request $request, int $plan): RedirectResponse
    {
        $d = $request->validate(['active' => ['required', 'boolean']]);
        $this->vouchers->setPlanActive($this->actor($request), $plan, (bool) $d['active']);

        return back()->with('status', 'Saved.');
    }

    public function storeBatch(Request $request): RedirectResponse
    {
        $d = $request->validate(['plan_id' => ['required', 'integer'], 'router_id' => ['required', 'integer'], 'quantity' => ['required', 'integer', 'min:1', 'max:'.Vouchers::MAX_BATCH]]);
        $id = $this->vouchers->createBatch($this->actor($request), (int) $d['plan_id'], (int) $d['router_id'], (int) $d['quantity']);

        return redirect()->route('admin.vouchers', ['batch' => $id])->with('status', 'The vouchers are made. Print them now: unsold codes are shown only to you.');
    }

    public function sell(Request $request): RedirectResponse
    {
        $d = $request->validate(['plan_id' => ['required', 'integer'], 'money_account_id' => ['required', 'integer'], 'note' => ['nullable', 'string', 'max:255']]);
        $sold = $this->vouchers->sell($this->actor($request), (int) $d['plan_id'], (int) $d['money_account_id'], $d['note'] ?? null);

        return back()->with('status', 'Sold. Give the customer this code.')->with('voucher', $sold);
    }

    public function void(Request $request, int $voucher): RedirectResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $this->vouchers->void($this->actor($request), $voucher, $d['reason']);

        return back()->with('status', 'The voucher is cancelled.');
    }
}
