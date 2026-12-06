<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Billing\BillingViews;
use App\Domain\Billing\InvoiceService;
use App\Domain\Billing\Reports;
use App\Domain\Billing\Taka;
use App\Domain\Permissions\PermissionException;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class BillingController extends Controller
{
    use ResolvesActor;

    public function __construct(
        private readonly BillingViews $views,
        private readonly InvoiceService $invoices,
        private readonly Reports $reports,
    ) {}

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);

        return Inertia::render('admin/Billing', [
            'invoices' => $this->views->invoices($actor, $request->query('status'), $request->query('q')),
            'filters' => ['status' => (string) $request->query('status', ''), 'q' => (string) $request->query('q', '')],
        ]);
    }

    public function generate(Request $request): RedirectResponse
    {
        $r = $this->invoices->generateNow($this->actor($request));

        return back()->with('status', "Billing run finished: {$r['created']} invoice(s) created, {$r['failed']} failed.");
    }

    public function store(Request $request): RedirectResponse
    {
        $d = $request->validate(['customer_code' => ['required', 'string', 'max:30'], 'description' => ['required', 'string', 'max:200'], 'amount' => ['required', 'string', 'max:20']]);
        $found = $this->views->customerByCode($this->actor($request), $d['customer_code']);
        $this->invoices->issueManual($this->actor($request), $found['customer']['id'], $d['description'], Taka::toMinor($d['amount']));

        return back()->with('status', 'Invoice issued.');
    }

    public function void(Request $request, int $invoice): RedirectResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $this->invoices->void($this->actor($request), $invoice, $d['reason']);

        return back()->with('status', 'Invoice voided.');
    }

    public function credit(Request $request, int $invoice): RedirectResponse
    {
        $d = $request->validate(['amount' => ['required', 'string', 'max:20'], 'reason' => ['required', 'string', 'max:255']]);
        $this->invoices->creditNote($this->actor($request), $invoice, Taka::toMinor($d['amount']), $d['reason']);

        return back()->with('status', 'Credit note issued.');
    }

    public function writeOff(Request $request, int $invoice): RedirectResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $this->invoices->writeOff($this->actor($request), $invoice, $d['reason']);

        return back()->with('status', 'Invoice written off.');
    }

    public function reports(Request $request): Response
    {
        $actor = $this->actor($request);
        $from = (string) $request->query('from', now()->startOfMonth()->toDateString());
        $to = (string) $request->query('to', now()->toDateString());
        $statement = null;
        if ($request->filled('customer')) {
            try {
                $statement = $this->reports->statement($actor, (string) $request->query('customer'));
            } catch (PermissionException $e) {
                $statement = ['error' => $e->getMessage()];
            }
        }

        return Inertia::render('admin/Reports', [
            'income' => $this->reports->income($actor, $from, $to),
            'receivables' => $this->reports->receivables($actor),
            'statement' => $statement,
            'filters' => ['from' => $from, 'to' => $to, 'customer' => (string) $request->query('customer', '')],
            'hasLedger' => DB::connection('tenant')->table('journals')->exists(),
        ]);
    }
}
