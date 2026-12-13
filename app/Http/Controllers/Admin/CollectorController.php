<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Billing\Taka;
use App\Domain\Collector\Collectors;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class CollectorController extends Controller
{
    use ResolvesActor;

    public function __construct(private readonly Collectors $collectors) {}

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);
        $db = DB::connection('tenant');
        $enrolled = $db->table('collectors')->pluck('user_id');

        return Inertia::render('admin/Collectors', [
            'collectors' => $this->collectors->list($actor),
            'settlements' => $this->collectors->pendingSettlements($actor),
            'candidates' => $db->table('users')->join('user_roles', 'user_roles.user_id', '=', 'users.id')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('roles.code', 'collector')
                ->where('users.status', 'active')->whereNotIn('users.id', $enrolled)->get(['users.id', 'users.name', 'users.email', 'users.phone'])->map(fn ($r): array => ['id' => $r->id, 'name' => $r->name, 'contact' => (string) ($r->phone ?: $r->email)])->all(),
            'accounts' => $db->table('money_accounts')->where('is_active', true)->whereIn('kind', ['cash_drawer', 'bank'])->orderBy('code')->get(['id', 'code', 'name'])->map(fn ($r): array => (array) $r)->all(),
        ]);
    }

    public function enrol(Request $request): RedirectResponse
    {
        $d = $request->validate(['user_id' => ['required', 'integer'], 'cash_limit_taka' => ['nullable', 'string', 'max:20']]);
        $this->collectors->enrol($this->actor($request), (int) $d['user_id'], $this->optional($d['cash_limit_taka'] ?? null));

        return back()->with('status', 'Collector added.');
    }

    public function show(Request $request, int $user): Response
    {
        return Inertia::render('admin/CollectorShow', $this->collectors->show($this->actor($request), $user));
    }

    public function update(Request $request, int $user): RedirectResponse
    {
        $d = $request->validate(['cash_limit_taka' => ['nullable', 'string', 'max:20'], 'status' => ['required', Rule::in(['active', 'suspended'])]]);
        $this->collectors->update($this->actor($request), $user, $this->optional($d['cash_limit_taka'] ?? null), $d['status']);

        return back()->with('status', 'Saved.');
    }

    public function assign(Request $request, int $user): RedirectResponse
    {
        $d = $request->validate(['codes' => ['required', 'string', 'max:4000'], 'route' => ['nullable', 'string', 'max:60']]);
        $r = $this->collectors->assign($this->actor($request), $user, preg_split('/[\s,]+/', $d['codes']) ?: [], $d['route'] ?? null);

        return back()->with('status', $r['assigned'].' customer(s) assigned'.($r['skipped'] === [] ? '.' : '; skipped: '.implode(', ', $r['skipped']).' (unknown, or another collector\'s).'));
    }

    public function release(Request $request, int $user, int $customer): RedirectResponse
    {
        $this->collectors->release($this->actor($request), $user, $customer);

        return back();
    }

    public function approve(Request $request, int $settlement): RedirectResponse
    {
        $d = $request->validate(['money_account_id' => ['required', 'integer']]);
        $this->collectors->approveSettlement($this->actor($request), $settlement, (int) $d['money_account_id']);

        return back()->with('status', 'Cash taken in.');
    }

    public function dispute(Request $request, int $settlement): RedirectResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);
        $this->collectors->disputeSettlement($this->actor($request), $settlement, $d['reason']);

        return back()->with('status', 'Marked as disputed.');
    }

    private function optional(?string $taka): int
    {
        return $taka === null || trim($taka) === '' ? 0 : Taka::toMinor($taka);
    }
}
