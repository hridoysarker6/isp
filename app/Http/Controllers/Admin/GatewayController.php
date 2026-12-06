<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Payments\Gateways\GatewayAccounts;
use App\Domain\Payments\Gateways\GatewayCatalog;
use App\Domain\Payments\Gateways\PaymentIntents;
use App\Domain\Payments\MoneyAccounts;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Online payment providers: the ISP's own merchant accounts. */
class GatewayController extends Controller
{
    use ResolvesActor;

    public function __construct(private readonly GatewayAccounts $gateways, private readonly MoneyAccounts $accounts, private readonly PaymentIntents $intents) {}

    public function index(Request $request): Response
    {
        return Inertia::render('admin/Gateways', [
            'gateways' => $this->gateways->list($this->actor($request), (string) config('tenancy.central_host'), $request->getScheme()),
            'fields' => collect(GatewayCatalog::providers())->map(fn (array $d): array => collect($d['fields'])->map(fn (array $f, string $k): array => ['key' => $k] + $f)->values()->all())->all(),
            'accounts' => $this->accounts->list(),
            'attempts' => $this->intents->recent(),
            'testResult' => $request->session()->get('gateway_test'),
        ]);
    }

    public function save(Request $request, string $provider): RedirectResponse
    {
        $d = $request->validate([
            'mode' => ['required', Rule::in(GatewayCatalog::MODES)],
            'money_account_id' => ['nullable', 'integer'],
            'values' => ['array'],
            'values.*' => ['nullable', 'string', 'max:4000'],
        ]);
        $this->gateways->save($this->actor($request), $provider, $d['mode'], $d['values'] ?? [], isset($d['money_account_id']) ? (int) $d['money_account_id'] : null);

        return back()->with('status', 'Saved. Test the connection before switching it on.');
    }

    public function test(Request $request, string $provider): RedirectResponse
    {
        $r = $this->gateways->test($this->actor($request), $provider);

        return back()->with('gateway_test', ['provider' => $provider] + $r)->with('status', $r['ok'] ? 'Connection works.' : null);
    }

    public function toggle(Request $request, string $provider): RedirectResponse
    {
        $d = $request->validate(['enabled' => ['required', 'boolean']]);
        $this->gateways->setEnabled($this->actor($request), $provider, (bool) $d['enabled']);

        return back()->with('status', $d['enabled'] ? 'Switched on.' : 'Switched off.');
    }

    public function rotate(Request $request, string $provider): RedirectResponse
    {
        $this->gateways->rotateWebhook($this->actor($request), $provider);

        return back()->with('status', 'New callback address created. Give it to the provider; the old one no longer works.');
    }
}
