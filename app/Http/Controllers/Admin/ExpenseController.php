<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Accounting\Expenses;
use App\Domain\Billing\BusinessClock;
use App\Domain\Permissions\PermissionResolver;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExpenseController extends Controller
{
    use ResolvesActor;

    public function __construct(private readonly Expenses $expenses, private readonly BusinessClock $clock) {}

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);
        $today = $this->clock->today();
        $from = (string) $request->query('from', $today->startOfMonth()->toDateString());
        $to = (string) $request->query('to', $today->toDateString());
        $status = (string) $request->query('status', '');
        $category = (int) $request->query('category', 0);
        $list = $this->expenses->list($actor, $status === '' ? null : $status, $from, $to, $category > 0 ? $category : null);
        $canReport = $this->canReport($actor);

        return Inertia::render('admin/Expenses', [
            'list' => $list,
            'report' => $canReport ? $this->expenses->report($actor, $from, $to) : null,
            'categories' => $this->expenses->categories(false),
            'accounts' => DB::connection('tenant')->table('money_accounts')->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name'])->map(fn ($r): array => (array) $r)->all(),
            'filters' => ['from' => $from, 'to' => $to, 'status' => $status, 'category' => $category],
            'today' => $today->toDateString(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'category_id' => ['required', 'integer'], 'amount' => ['required', 'numeric', 'min:0.01', 'max:99999999'], 'money_account_id' => ['required', 'integer'],
            'expense_date' => ['required', 'date_format:Y-m-d'], 'vendor' => ['nullable', 'string', 'max:120'], 'note' => ['nullable', 'string', 'max:255'],
            'receipt' => ['nullable', 'file', 'max:5120', 'mimes:jpg,jpeg,png,pdf'],
        ]);
        $r = $this->expenses->create($this->actor($request), (int) $d['category_id'], (int) round(((float) $d['amount']) * 100), (int) $d['money_account_id'], $d['expense_date'],
            $d['vendor'] ?? null, $d['note'] ?? null, $request->file('receipt'));

        return back()->with('status', $r['status'] === 'approved' ? 'The expense is recorded.' : 'The expense is waiting for approval.');
    }

    public function approve(Request $request, int $expense): RedirectResponse
    {
        $d = $request->validate(['note' => ['nullable', 'string', 'max:255']]);
        $this->expenses->approve($this->actor($request), $expense, $d['note'] ?? null);

        return back()->with('status', 'The expense is approved and recorded.');
    }

    public function reject(Request $request, int $expense): RedirectResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $this->expenses->reject($this->actor($request), $expense, $d['reason']);

        return back()->with('status', 'The expense was rejected.');
    }

    public function void(Request $request, int $expense): RedirectResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $this->expenses->void($this->actor($request), $expense, $d['reason']);

        return back()->with('status', 'The expense was cancelled.');
    }

    public function receipt(Request $request, int $expense): BinaryFileResponse
    {
        $f = $this->expenses->receipt($this->actor($request), $expense);
        $ext = mb_strtolower(pathinfo($f['path'], PATHINFO_EXTENSION));

        return response()->file($f['path'], ['Content-Type' => $ext === 'pdf' ? 'application/pdf' : ($ext === 'png' ? 'image/png' : 'image/jpeg'),
            'Content-Disposition' => 'inline; filename="'.rawurlencode($f['name']).'"', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function categoryAdd(Request $request): RedirectResponse
    {
        $d = $request->validate(['name' => ['required', 'string', 'max:80']]);
        $this->expenses->addCategory($this->actor($request), $d['name']);

        return back();
    }

    public function categoryToggle(Request $request, int $category): RedirectResponse
    {
        $this->expenses->toggleCategory($this->actor($request), $category);

        return back();
    }

    public function csv(Request $request): StreamedResponse
    {
        $actor = $this->actor($request);
        $from = (string) $request->query('from', '');
        $to = (string) $request->query('to', '');
        $rows = $this->expenses->list($actor, 'approved', $from, $to, null, 500)['rows'];

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w') ?: throw new RuntimeException('No output stream.');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['date', 'category', 'vendor', 'note', 'paid_from', 'amount']);
            foreach ($rows as $r) {
                // text starting with = + - @ would run as a formula in Excel
                $safe = fn (?string $v): string => $v !== null && preg_match('/^[=+\-@]/', $v) === 1 ? "'".$v : (string) $v;
                fputcsv($out, [$r['date'], $r['category'], $safe($r['vendor']), $safe($r['note']), $r['account'], $r['amount_minor'] / 100]);
            }
            fclose($out);
        }, 'expenses.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function canReport(int $actor): bool
    {
        return app(PermissionResolver::class)->check($actor, 'reports.financial', readOnly: true)->allowed();
    }
}
