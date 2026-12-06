<?php

declare(strict_types=1);

namespace App\Http\Controllers\Reseller;

use App\Domain\Payments\PaymentService;
use App\Domain\Reseller\ResellerPortal;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use stdClass;

/** A reseller's own screen. Whose reseller it is comes from the signed-in user, never from the URL or the form. */
class PortalController extends Controller
{
    public function __construct(private readonly ResellerPortal $portal) {}

    public function index(Request $request): Response
    {
        return Inertia::render('reseller/Portal', $this->portal->dashboard($this->member($request)));
    }

    public function recharge(Request $request, int $connection): RedirectResponse
    {
        $this->portal->recharge($this->member($request), $connection);

        return back()->with('status', 'Recharged.');
    }

    public function topup(Request $request): RedirectResponse
    {
        $d = $request->validate(['amount_taka' => ['required', 'string', 'max:20'], 'method' => ['required', Rule::in(PaymentService::METHODS)], 'trx_id' => ['nullable', 'string', 'max:60'], 'note' => ['nullable', 'string', 'max:255']]);
        $this->portal->requestTopup($this->member($request), $d['amount_taka'], $d['method'], $d['trx_id'] ?? null, $d['note'] ?? null);

        return back()->with('status', 'Sent to the ISP. Your wallet is credited once they confirm the payment.');
    }

    public function customer(Request $request): RedirectResponse
    {
        $d = $request->validate(['name' => ['required', 'string', 'max:120'], 'phone' => ['required', 'string', 'max:20'], 'address' => ['nullable', 'string', 'max:255'], 'package_id' => ['required', 'integer'],
            'pppoe_username' => ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9._-]+$/'], 'pppoe_password' => ['required', 'string', 'min:6', 'max:60']]);
        $r = $this->portal->createCustomer($this->member($request), ['name' => $d['name'], 'phone' => $d['phone'], 'address' => $d['address'] ?? null, 'package_id' => (int) $d['package_id'],
            'pppoe_username' => $d['pppoe_username'], 'pppoe_password' => $d['pppoe_password']]);

        return back()->with('status', __('Customer :code signed up. The ISP will switch the line on after the install.', ['code' => $r['code']]));
    }

    public function suspend(Request $request, int $connection): RedirectResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:200']]);
        $this->portal->suspend($this->member($request), $connection, $d['reason']);

        return back()->with('status', 'Line suspended.');
    }

    public function unsuspend(Request $request, int $connection): RedirectResponse
    {
        $this->portal->unsuspend($this->member($request), $connection);

        return back()->with('status', 'Line switched back on.');
    }

    private function member(Request $request): stdClass
    {
        return $this->portal->membership((int) $request->user()?->getAuthIdentifier()) ?? abort(403);
    }
}
