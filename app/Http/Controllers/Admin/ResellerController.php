<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Billing\Taka;
use App\Domain\Payments\PaymentService;
use App\Domain\Reseller\ResellerLogins;
use App\Domain\Reseller\Resellers;
use App\Domain\Reseller\ResellerWallet;
use App\Http\Controllers\Controller;
use App\Rules\BangladeshMobile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class ResellerController extends Controller
{
    use ResolvesActor;

    public function __construct(private readonly Resellers $resellers, private readonly ResellerWallet $wallet, private readonly ResellerLogins $logins) {}

    public function index(Request $request): Response
    {
        return Inertia::render('admin/Resellers', ['resellers' => $this->resellers->list($this->actor($request))]);
    }

    public function store(Request $request): RedirectResponse
    {
        $id = $this->resellers->create($this->actor($request), $this->fields($request));

        return redirect()->route('admin.resellers.show', $id)->with('status', 'Reseller created.');
    }

    public function show(Request $request, int $reseller): Response
    {
        return Inertia::render('admin/ResellerShow', $this->resellers->show($this->actor($request), $reseller));
    }

    public function update(Request $request, int $reseller): RedirectResponse
    {
        $extra = $request->validate(['status' => ['sometimes', Rule::in(['active', 'suspended'])]]);
        $this->resellers->update($this->actor($request), $reseller, $this->fields($request) + $extra);

        return back()->with('status', 'Saved.');
    }

    public function rate(Request $request, int $reseller): RedirectResponse
    {
        $d = $request->validate(['package_id' => ['required', 'integer'], 'wholesale_taka' => ['required', 'string', 'max:20']]);
        $this->resellers->setRate($this->actor($request), $reseller, (int) $d['package_id'], Taka::toMinor($d['wholesale_taka']));

        return back()->with('status', 'Rate saved.');
    }

    public function rateRemove(Request $request, int $reseller, int $package): RedirectResponse
    {
        $this->resellers->removeRate($this->actor($request), $reseller, $package);

        return back();
    }

    public function assign(Request $request, int $reseller): RedirectResponse
    {
        $d = $request->validate(['codes' => ['required', 'string', 'max:2000']]);
        $r = $this->resellers->assign($this->actor($request), $reseller, preg_split('/[\s,]+/', $d['codes']) ?: []);

        return back()->with('status', $r['assigned'].' customer(s) assigned'.($r['skipped'] === [] ? '.' : '; skipped: '.implode(', ', $r['skipped']).' (unknown, or already another reseller\'s).'));
    }

    public function release(Request $request, int $reseller, int $customer): RedirectResponse
    {
        $this->resellers->release($this->actor($request), $reseller, $customer);

        return back();
    }

    public function topup(Request $request, int $reseller): RedirectResponse
    {
        $d = $request->validate(['amount_taka' => ['required', 'string', 'max:20'], 'method' => ['required', Rule::in(PaymentService::METHODS)],
            'trx_id' => ['nullable', 'string', 'max:60'], 'money_account_id' => ['required', 'integer'], 'note' => ['nullable', 'string', 'max:255']]);
        $this->wallet->requestTopup($this->actor($request), $reseller, Taka::toMinor($d['amount_taka']), $d['method'], $d['trx_id'] ?? null, (int) $d['money_account_id'], $d['note'] ?? null);

        return back()->with('status', 'Top-up recorded; a second person has to approve it.');
    }

    public function approveTopup(Request $request, int $topup): RedirectResponse
    {
        $d = $request->validate(['money_account_id' => ['nullable', 'integer']]);
        $this->wallet->approveTopup($this->actor($request), $topup, isset($d['money_account_id']) ? (int) $d['money_account_id'] : null);

        return back()->with('status', 'Top-up approved; the wallet is credited.');
    }

    public function rejectTopup(Request $request, int $topup): RedirectResponse
    {
        $this->wallet->rejectTopup($this->actor($request), $topup);

        return back()->with('status', 'Top-up rejected.');
    }

    public function loginAdd(Request $request, int $reseller): RedirectResponse
    {
        $d = $request->validate(['name' => ['required', 'string', 'max:120'], 'phone' => ['required', 'string', 'max:20', new BangladeshMobile], 'email' => ['nullable', 'email', 'max:190'], 'role' => ['required', Rule::in(['owner', 'staff'])], 'password' => ['required', 'string', Password::defaults()]]);
        $this->logins->add($this->actor($request), $reseller, $d['name'], $d['email'] ?? null, $d['role'], $d['password'], $d['phone']);

        return back()->with('status', 'Login created. They must change the password when they first sign in.');
    }

    public function loginActive(Request $request, int $reseller, int $user): RedirectResponse
    {
        $d = $request->validate(['active' => ['required', 'boolean']]);
        $this->logins->setActive($this->actor($request), $reseller, $user, (bool) $d['active']);

        return back();
    }

    public function loginReset(Request $request, int $reseller, int $user): RedirectResponse
    {
        $d = $request->validate(['password' => ['required', 'string', Password::defaults()]]);
        $this->logins->resetPassword($this->actor($request), $reseller, $user, $d['password']);

        return back()->with('status', 'Password reset. They must change it when they next sign in.');
    }

    public function recharge(Request $request, int $reseller, int $connection): RedirectResponse
    {
        $this->wallet->recharge($this->actor($request), $reseller, $connection);

        return back()->with('status', 'Recharged from the reseller wallet.');
    }

    public function voidRecharge(Request $request, int $recharge): RedirectResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);
        $this->wallet->voidRecharge($this->actor($request), $recharge, $d['reason']);

        return back()->with('status', 'Recharge undone.');
    }

    /** @return array{name: string, phone: ?string, email: ?string, address: ?string, credit_limit_minor: int, low_balance_minor: int, note: ?string} */
    private function fields(Request $request): array
    {
        $d = $request->validate(['name' => ['required', 'string', 'max:120'], 'phone' => ['nullable', 'string', 'max:30'], 'email' => ['nullable', 'email', 'max:190'], 'address' => ['nullable', 'string', 'max:255'],
            'credit_limit_taka' => ['nullable', 'string', 'max:20'], 'low_balance_taka' => ['nullable', 'string', 'max:20'], 'note' => ['nullable', 'string', 'max:2000'],
            'can_create_customer' => ['sometimes', 'boolean'], 'can_suspend' => ['sometimes', 'boolean']]);

        return ['name' => $d['name'], 'phone' => $d['phone'] ?? null, 'email' => $d['email'] ?? null, 'address' => $d['address'] ?? null,
            'credit_limit_minor' => $this->optional($d['credit_limit_taka'] ?? null), 'low_balance_minor' => $this->optional($d['low_balance_taka'] ?? null), 'note' => $d['note'] ?? null,
            'can_create_customer' => $request->boolean('can_create_customer'), 'can_suspend' => $request->boolean('can_suspend')];
    }

    private function optional(?string $taka): int
    {
        return $taka === null || trim($taka) === '' ? 0 : Taka::toMinor($taka);
    }
}
