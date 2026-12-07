<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Approvals\ApprovalDesk;
use App\Domain\Billing\BillingViews;
use App\Domain\Billing\Recharges;
use App\Domain\Billing\Taka;
use App\Domain\Payments\MoneyAccounts;
use App\Domain\Payments\PaymentService;
use App\Domain\Payments\TellerSessions;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class PaymentController extends Controller
{
    use ResolvesActor;

    public function __construct(
        private readonly BillingViews $views,
        private readonly PaymentService $payments,
        private readonly MoneyAccounts $accounts,
        private readonly TellerSessions $teller,
        private readonly Recharges $recharges,
    ) {}

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);

        return Inertia::render('admin/Payments', [
            'payments' => $this->views->payments($actor),
            'accounts' => $this->accounts->list(),
            'accountKinds' => MoneyAccounts::KINDS,
            'sessions' => $this->views->tellerSessions($actor),
            'mySession' => $this->teller->openFor($actor),
            'lookup' => $request->query('customer') === null ? null : $this->views->customerByCode($actor, (string) $request->query('customer')),
        ]);
    }

    public function receive(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'customer_code' => ['required', 'string', 'max:30'], 'amount' => ['required', 'string', 'max:20'], 'method' => ['required', 'string', 'max:10'],
            'money_account_id' => ['required', 'integer'], 'trx_id' => ['nullable', 'string', 'max:60'], 'connection_id' => ['nullable', 'integer'], 'token' => ['required', 'string', 'max:60'],
        ]);
        $actor = $this->actor($request);
        $found = $this->views->customerByCode($actor, $d['customer_code']);
        $r = $this->payments->receive($actor, $found['customer']['id'], Taka::toMinor($d['amount']), $d['method'], $d['method'] === 'cash' ? 'counter' : 'manual',
            (int) $d['money_account_id'], 'form:'.$d['token'], $d['trx_id'] ?: null, isset($d['connection_id']) ? (int) $d['connection_id'] : null);

        return back()->with('status', ($r['duplicate'] ? 'This payment was already recorded: ' : 'Payment received: ')."receipt {$r['receipt_no']}.");
    }

    public function reverse(Request $request, int $payment): RedirectResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $this->payments->reverse($this->actor($request), $payment, $d['reason']);

        return back()->with('status', 'Payment reversed.');
    }

    public function refund(Request $request, int $payment): RedirectResponse
    {
        $d = $request->validate(['amount' => ['required', 'string', 'max:20'], 'reason' => ['required', 'string', 'max:255'], 'money_account_id' => ['required', 'integer']]);
        $sent = app(ApprovalDesk::class)->refund($this->actor($request), $payment, Taka::toMinor($d['amount']), $d['reason'], (int) $d['money_account_id']);

        return back()->with('status', $sent ? 'This is more than your limit, so it was sent for approval.' : 'Refund recorded.');
    }

    public function recharge(Request $request, int $connection): RedirectResponse
    {
        $this->recharges->rechargeNow($this->actor($request), $connection);

        return back()->with('status', 'Recharged.');
    }

    public function account(Request $request): RedirectResponse
    {
        $d = $request->validate(['code' => ['required', 'string', 'max:40'], 'name' => ['required', 'string', 'max:100'], 'kind' => ['required', 'string', 'max:12'], 'identifier' => ['nullable', 'string', 'max:40']]);
        $this->accounts->create($this->actor($request), Str::upper($d['code']), $d['name'], $d['kind'], $d['identifier'] ?: null);

        return back()->with('status', 'Money account added.');
    }

    public function openTeller(Request $request): RedirectResponse
    {
        $d = $request->validate(['money_account_id' => ['required', 'integer'], 'opening' => ['nullable', 'string', 'max:20']]);
        $this->teller->open($this->actor($request), (int) $d['money_account_id'], ($d['opening'] ?? '') === '' ? 0 : Taka::toMinor($d['opening']));

        return back()->with('status', 'Teller session opened.');
    }

    public function closeTeller(Request $request, int $session): RedirectResponse
    {
        $d = $request->validate(['counted' => ['required', 'string', 'max:20'], 'note' => ['nullable', 'string', 'max:255']]);
        $r = $this->teller->close($this->actor($request), $session, Taka::toMinor($d['counted']), $d['note'] ?? null);

        return back()->with('status', __('Session closed. Expected :expected, counted :counted, difference :diff.', ['expected' => Taka::format($r['expected_minor']), 'counted' => Taka::format($r['counted_minor']), 'diff' => Taka::format($r['difference_minor'])]));
    }
}
