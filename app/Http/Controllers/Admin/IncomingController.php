<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Billing\BillingViews;
use App\Domain\Payments\IncomingPayments;
use App\Domain\Payments\MoneyAccounts;
use App\Domain\Payments\StatementReconciler;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class IncomingController extends Controller
{
    use ResolvesActor;

    public function __construct(
        private readonly IncomingPayments $incoming,
        private readonly BillingViews $views,
        private readonly MoneyAccounts $accounts,
        private readonly StatementReconciler $statements,
    ) {}

    public function index(Request $request): Response
    {
        return Inertia::render('admin/Unmatched', [
            'queue' => $this->incoming->queue($this->actor($request)),
            'accounts' => $this->accounts->list(),
            'deviceToken' => $request->session()->get('device_token'),
            'report' => $request->session()->get('statement_report'),
        ]);
    }

    public function match(Request $request, int $incoming): RedirectResponse
    {
        $d = $request->validate(['customer_code' => ['required', 'string', 'max:30'], 'remember' => ['nullable', 'boolean']]);
        $actor = $this->actor($request);
        $found = $this->views->customerByCode($actor, $d['customer_code']);
        $this->incoming->manualMatch($actor, $incoming, $found['customer']['id'], null, (bool) ($d['remember'] ?? false));

        return back()->with('status', 'Payment matched and applied.');
    }

    public function reject(Request $request, int $incoming): RedirectResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'max:120']]);
        $this->incoming->reject($this->actor($request), $incoming, $d['reason']);

        return back()->with('status', 'Payment rejected.');
    }

    public function device(Request $request): RedirectResponse
    {
        $d = $request->validate(['name' => ['required', 'string', 'max:80'], 'money_account_id' => ['required', 'integer']]);
        $made = $this->incoming->registerDevice($this->actor($request), $d['name'], (int) $d['money_account_id']);

        return back()->with('device_token', $made['token'])->with('status', 'Device registered. Copy the token now; it is shown only once.');
    }

    public function statement(Request $request): RedirectResponse
    {
        $d = $request->validate(['money_account_id' => ['required', 'integer'], 'provider' => ['required', 'in:bkash,nagad,rocket,bank'], 'csv' => ['required', 'string', 'max:200000']]);
        $report = $this->statements->import($this->actor($request), (int) $d['money_account_id'], $d['provider'], $d['csv']);

        return back()->with('statement_report', $report)->with('status', 'Statement compared.');
    }
}
