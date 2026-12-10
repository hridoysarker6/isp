<?php

declare(strict_types=1);

namespace App\Domain\Accounting;

use App\Domain\Billing\BusinessClock;
use App\Domain\Billing\Reports;
use App\Domain\Ledger\Dto\JournalData;
use App\Domain\Ledger\Dto\JournalLineData as L;
use App\Domain\Ledger\LedgerService;
use App\Domain\Ledger\Models\Journal;
use App\Domain\Ledger\Money;
use App\Domain\Payments\PaymentService;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use App\Domain\Permissions\PermissionResolver;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use stdClass;

/**
 * Money out (docs/08 §২.৭): what the ISP spends to run. A cost is posted to the ledger the moment it is approved —
 * straight away when the person entering it may approve that amount, otherwise after someone who may.
 */
final class Expenses
{
    public const STATUSES = ['pending', 'approved', 'rejected', 'void'];

    private const MAX_RECEIPT_BYTES = 5_242_880;

    /** Ledger accounts that are costs of earning the income, shown apart from running costs. */
    private const DIRECT_COSTS = ['COMMISSION_EXPENSE', 'RESELLER_COMMISSION_EXPENSE', 'GATEWAY_FEE_EXPENSE'];

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly PermissionResolver $resolver,
        private readonly AuditLogger $audit,
        private readonly LedgerService $ledger,
        private readonly BusinessClock $clock,
        private readonly Reports $reports,
    ) {}

    /** @return array{id: int, status: string} */
    public function create(int $actorId, int $categoryId, int $amountMinor, int $moneyAccountId, string $date, ?string $vendor, ?string $note, ?UploadedFile $receipt = null): array
    {
        $this->authorizer->ensure($actorId, 'expenses.create');
        if ($amountMinor < 1 || $amountMinor > 100_000_000_00) {
            throw new PermissionException('Enter an amount above zero.');
        }
        $day = $this->date($date);
        if ($day->greaterThan($this->clock->today())) {
            throw new PermissionException('An expense cannot be dated in the future.');
        }
        $db = DB::connection('tenant');
        $db->table('expense_categories')->where('id', $categoryId)->where('is_active', true)->first() ?? throw new PermissionException('Pick a cost category.');
        $db->table('money_accounts')->where('id', $moneyAccountId)->where('is_active', true)->first() ?? throw new PermissionException('Pick the account the money was paid from.');
        [$path, $name] = $receipt === null ? [null, null] : $this->storeReceipt($receipt);
        $autoApprove = $this->resolver->check($actorId, 'expenses.approve', null, $amountMinor)->allowed();

        return $db->transaction(function () use ($db, $actorId, $categoryId, $amountMinor, $moneyAccountId, $day, $vendor, $note, $path, $name, $autoApprove): array {
            $id = (int) $db->table('expenses')->insertGetId([
                'category_id' => $categoryId, 'amount_minor' => $amountMinor, 'money_account_id' => $moneyAccountId, 'expense_date' => $day->toDateString(),
                'vendor' => $vendor === null || trim($vendor) === '' ? null : mb_substr(trim($vendor), 0, 120),
                'note' => $note === null || trim($note) === '' ? null : mb_substr(trim($note), 0, 255),
                'receipt_path' => $path, 'receipt_name' => $name, 'status' => 'pending', 'created_by' => $actorId, 'created_at' => $this->clock->nowUtc(),
            ]);
            $this->audit->record($actorId, 'expense.created', 'allowed', 'expense', $id, meta: ['amount_minor' => $amountMinor, 'auto' => $autoApprove]);
            if ($autoApprove) {
                $this->approveRow($id, $actorId, null);
            }

            return ['id' => $id, 'status' => $autoApprove ? 'approved' : 'pending'];
        });
    }

    public function approve(int $actorId, int $expenseId, ?string $note = null): void
    {
        DB::connection('tenant')->transaction(function () use ($actorId, $expenseId, $note): void {
            $e = $this->lock($expenseId);
            $this->authorizer->ensure($actorId, 'expenses.approve', amount: (int) $e->amount_minor);
            if ($e->status !== 'pending') {
                throw new PermissionException('This expense is no longer waiting for approval.');
            }
            $this->approveRow($expenseId, $actorId, $note);
        });
    }

    public function reject(int $actorId, int $expenseId, string $reason): void
    {
        DB::connection('tenant')->transaction(function () use ($actorId, $expenseId, $reason): void {
            $e = $this->lock($expenseId);
            $this->authorizer->ensure($actorId, 'expenses.approve', amount: (int) $e->amount_minor);
            if ($e->status !== 'pending') {
                throw new PermissionException('This expense is no longer waiting for approval.');
            }
            DB::connection('tenant')->table('expenses')->where('id', $expenseId)->update(['status' => 'rejected', 'approved_by' => $actorId, 'approved_at' => $this->clock->nowUtc(), 'decision_note' => mb_substr($reason, 0, 255)]);
            $this->audit->record($actorId, 'expense.rejected', 'allowed', 'expense', $expenseId, meta: ['reason' => $reason]);
        });
    }

    /** An approved expense entered by mistake: the ledger gets the mirror image, nothing is deleted. */
    public function void(int $actorId, int $expenseId, string $reason): void
    {
        DB::connection('tenant')->transaction(function () use ($actorId, $expenseId, $reason): void {
            $e = $this->lock($expenseId);
            $this->authorizer->ensure($actorId, 'expenses.approve', amount: (int) $e->amount_minor);
            if ($e->status !== 'approved' || $e->journal_id === null) {
                throw new PermissionException('Only an approved expense can be cancelled.');
            }
            $journal = Journal::query()->whereKey((int) $e->journal_id)->firstOrFail();
            $this->ledger->reverse($journal, "expense-void:{$expenseId}", 'Expense cancelled: '.$reason, $actorId);
            DB::connection('tenant')->table('expenses')->where('id', $expenseId)->update(['status' => 'void', 'decision_note' => mb_substr($reason, 0, 255)]);
            $this->audit->record($actorId, 'expense.voided', 'allowed', 'expense', $expenseId, meta: ['reason' => $reason, 'amount_minor' => (int) $e->amount_minor]);
        });
    }

    /**
     * @return array{rows: list<array<string, mixed>>, pending: int, pending_minor: int, can_approve: bool}
     */
    public function list(int $actorId, ?string $status = null, ?string $from = null, ?string $to = null, ?int $categoryId = null, int $limit = 100): array
    {
        $this->assertCanView($actorId);
        $db = DB::connection('tenant');
        $q = $db->table('expenses')->join('expense_categories', 'expense_categories.id', '=', 'expenses.category_id')
            ->join('money_accounts', 'money_accounts.id', '=', 'expenses.money_account_id')->leftJoin('users', 'users.id', '=', 'expenses.created_by');
        if ($status !== null && in_array($status, self::STATUSES, true)) {
            $q->where('expenses.status', $status);
        }
        if ($from !== null && $from !== '') {
            $q->where('expenses.expense_date', '>=', $this->date($from)->toDateString());
        }
        if ($to !== null && $to !== '') {
            $q->where('expenses.expense_date', '<=', $this->date($to)->toDateString());
        }
        if ($categoryId !== null) {
            $q->where('expenses.category_id', $categoryId);
        }
        $rows = $q->orderByDesc('expenses.expense_date')->orderByDesc('expenses.id')->limit(max(1, min($limit, 500)))
            ->get(['expenses.*', 'expense_categories.name as category', 'money_accounts.name as account', 'users.name as entered_by'])
            ->map(fn (stdClass $r): array => [
                'id' => (int) $r->id, 'date' => (string) $r->expense_date, 'category' => (string) $r->category, 'amount_minor' => (int) $r->amount_minor, 'account' => (string) $r->account,
                'vendor' => $r->vendor, 'note' => $r->note, 'status' => (string) $r->status, 'has_receipt' => $r->receipt_path !== null, 'entered_by' => $r->entered_by,
                'decision_note' => $r->decision_note,
            ])->all();
        $rows = array_values($rows);
        $pending = $db->table('expenses')->where('status', 'pending');

        return ['rows' => $rows, 'pending' => (clone $pending)->count(), 'pending_minor' => (int) (clone $pending)->sum('amount_minor'),
            'can_approve' => $this->resolver->check($actorId, 'expenses.approve')->allowed()];
    }

    /** @return list<array{id: int, code: string, name: string, is_active: bool}> */
    public function categories(bool $activeOnly = true): array
    {
        $q = DB::connection('tenant')->table('expense_categories')->orderBy('sort')->orderBy('name');
        if ($activeOnly) {
            $q->where('is_active', true);
        }

        $rows = $q->get()->map(fn (stdClass $r): array => ['id' => (int) $r->id, 'code' => (string) $r->code, 'name' => (string) $r->name, 'is_active' => (bool) $r->is_active])->all();

        return array_values($rows);
    }

    public function addCategory(int $actorId, string $name): void
    {
        $this->authorizer->ensure($actorId, 'org.manage');
        $name = trim($name);
        $code = Str::slug($name, '_');
        if ($name === '' || $code === '') {
            $code = 'c'.substr(md5($name), 0, 8);
        }
        $db = DB::connection('tenant');
        if ($name === '' || $db->table('expense_categories')->where('code', $code)->orWhere('name', $name)->exists()) {
            throw new PermissionException('Give the category a new name.');
        }
        $db->table('expense_categories')->insert(['code' => mb_substr($code, 0, 32), 'name' => mb_substr($name, 0, 80), 'sort' => 50, 'is_active' => true]);
        $this->audit->record($actorId, 'expense.category_added', 'allowed', meta: ['name' => $name]);
    }

    public function toggleCategory(int $actorId, int $categoryId): void
    {
        $this->authorizer->ensure($actorId, 'org.manage');
        $db = DB::connection('tenant');
        $c = $db->table('expense_categories')->where('id', $categoryId)->first() ?? throw new PermissionException('Unknown category.');
        if ($c->code === 'other') {
            throw new PermissionException('The "Other" category stays on.');
        }
        $db->table('expense_categories')->where('id', $categoryId)->update(['is_active' => ! (bool) $c->is_active]);
        $this->audit->record($actorId, 'expense.category_toggled', 'allowed', meta: ['code' => $c->code]);
    }

    /**
     * Opens a receipt; looking at one is an audited event.
     *
     * @return array{path: string, name: string}
     */
    public function receipt(int $actorId, int $expenseId): array
    {
        $this->assertCanView($actorId);
        $e = DB::connection('tenant')->table('expenses')->where('id', $expenseId)->first() ?? throw new PermissionException('Unknown expense.');
        if ($e->receipt_path === null || ! Storage::disk('tenant')->exists((string) $e->receipt_path)) {
            throw new PermissionException('There is no receipt on file.');
        }
        $this->audit->record($actorId, 'expense.receipt_viewed', 'allowed', 'expense', $expenseId);

        return ['path' => Storage::disk('tenant')->path((string) $e->receipt_path), 'name' => (string) ($e->receipt_name ?? 'receipt')];
    }

    /**
     * Spending by category and month, and profit and loss for the range (income − deductions − direct costs − running costs).
     *
     * @return array{from: string, to: string, by_category: list<array<string, mixed>>, months: list<array<string, mixed>>, profit: array<string, int>}
     */
    public function report(int $actorId, string $from, string $to): array
    {
        $this->authorizer->ensure($actorId, 'reports.financial', readOnly: true);
        $f = $this->date($from)->toDateString();
        $t = $this->date($to)->toDateString();
        if ($f > $t) {
            throw new PermissionException('Pick a valid date range.');
        }
        $db = DB::connection('tenant');
        $byCategory = $db->table('expenses')->join('expense_categories', 'expense_categories.id', '=', 'expenses.category_id')->where('expenses.status', 'approved')
            ->whereBetween('expenses.expense_date', [$f, $t])->groupBy('expense_categories.id', 'expense_categories.name')->orderByDesc(DB::raw('SUM(expenses.amount_minor)'))
            ->selectRaw('expense_categories.name as category, COUNT(*) as count, SUM(expenses.amount_minor) as amount_minor')->get()
            ->map(fn (stdClass $r): array => ['category' => (string) $r->category, 'count' => (int) $r->count, 'amount_minor' => (int) $r->amount_minor])->all();
        $byCategory = array_values($byCategory);

        $income = $this->reports->income($actorId, $f, $t)['lines'];
        $revenue = $income['subscription_revenue'] + $income['connection_fee_revenue'] + $income['late_fee_revenue'] + $income['bad_debt_recovered'];
        $deductions = $income['discounts_given'] + $income['written_off'];
        $direct = 0;
        foreach (self::DIRECT_COSTS as $code) {
            $direct += $this->net($code, $f, $t);
        }
        $salary = $this->net('SALARY_EXPENSE', $f, $t);
        if ($salary !== 0) {
            $byCategory[] = ['category' => 'Salary (payroll)', 'count' => (int) $db->table('payroll_runs')->where('status', 'paid')->whereBetween('paid_on', [$f, $t])->count(), 'amount_minor' => $salary];
            usort($byCategory, fn (array $a, array $b): int => $b['amount_minor'] <=> $a['amount_minor']);
        }
        $running = $this->net('OPERATING_EXPENSE', $f, $t) + $salary;

        return ['from' => $f, 'to' => $t, 'by_category' => $byCategory, 'months' => $this->months($f, $t), 'profit' => [
            'revenue_minor' => $revenue, 'deductions_minor' => $deductions, 'direct_costs_minor' => $direct, 'running_costs_minor' => $running,
            'profit_minor' => $revenue - $deductions - $direct - $running,
        ]];
    }

    private function approveRow(int $expenseId, int $actorId, ?string $note): void
    {
        $db = DB::connection('tenant');
        $e = $db->table('expenses')->where('id', $expenseId)->first() ?? throw new PermissionException('Unknown expense.');
        $account = $db->table('money_accounts')->where('id', $e->money_account_id)->first() ?? throw new PermissionException('Unknown money account.');
        $journalId = $this->ledger->post(new JournalData('expense', $this->date((string) $e->expense_date), "expense:{$expenseId}", [
            L::debit('OPERATING_EXPENSE', Money::ofMinor((int) $e->amount_minor)),
            L::credit(PaymentService::LEDGER[$account->kind] ?? 'CASH_ON_HAND', Money::ofMinor((int) $e->amount_minor), 'money_account', (int) $e->money_account_id),
        ], 'expense', $expenseId, $e->vendor === null ? 'Expense' : 'Expense: '.$e->vendor, $actorId))->id;
        $db->table('expenses')->where('id', $expenseId)->update([
            'status' => 'approved', 'journal_id' => $journalId, 'approved_by' => $actorId, 'approved_at' => $this->clock->nowUtc(),
            'decision_note' => $note === null ? null : mb_substr($note, 0, 255),
        ]);
        $this->audit->record($actorId, 'expense.approved', 'allowed', 'expense', $expenseId, meta: ['amount_minor' => (int) $e->amount_minor]);
    }

    private function lock(int $expenseId): stdClass
    {
        return DB::connection('tenant')->table('expenses')->where('id', $expenseId)->lockForUpdate()->first() ?? throw new PermissionException('Unknown expense.');
    }

    private function assertCanView(int $actorId): void
    {
        if (! $this->resolver->check($actorId, 'expenses.create', readOnly: true)->allowed()) {
            $this->authorizer->ensure($actorId, 'reports.financial', readOnly: true);
        }
    }

    private function date(string $value): CarbonImmutable
    {
        try {
            $d = CarbonImmutable::createFromFormat('!Y-m-d', $value, 'Asia/Dhaka');
        } catch (InvalidFormatException) {
            $d = null;
        }
        if ($d === null || $d->format('Y-m-d') !== $value) {
            throw new PermissionException('Pick a valid date.');
        }

        return $d;
    }

    /** Net debit of an expense account over the range (a reversal brings it back down). */
    private function net(string $code, string $from, string $to): int
    {
        $row = DB::connection('tenant')->table('journal_lines')->join('journals', 'journals.id', '=', 'journal_lines.journal_id')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'journal_lines.account_id')->where('ledger_accounts.code', $code)
            ->whereBetween('journals.business_date', [$from, $to])->selectRaw('COALESCE(SUM(debit_minor),0) as d, COALESCE(SUM(credit_minor),0) as c')->first();

        return $row === null ? 0 : (int) $row->d - (int) $row->c;
    }

    /** @return list<array{month: string, revenue_minor: int, cost_minor: int, profit_minor: int}> */
    private function months(string $from, string $to): array
    {
        $sums = DB::connection('tenant')->table('journal_lines')->join('journals', 'journals.id', '=', 'journal_lines.journal_id')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'journal_lines.account_id')->whereBetween('journals.business_date', [$from, $to])
            ->whereIn('ledger_accounts.type', ['income', 'expense'])->groupBy('month', 'ledger_accounts.type')
            ->selectRaw("DATE_FORMAT(journals.business_date, '%Y-%m') as month, ledger_accounts.type as type, SUM(credit_minor) - SUM(debit_minor) as net")->get();
        $out = [];
        foreach ($sums as $r) {
            $m = (string) $r->month;
            $out[$m] ??= ['month' => $m, 'revenue_minor' => 0, 'cost_minor' => 0, 'profit_minor' => 0];
            if ($r->type === 'income') {
                $out[$m]['revenue_minor'] += (int) $r->net;
            } else {
                $out[$m]['cost_minor'] += -(int) $r->net;
            }
        }
        ksort($out);
        foreach ($out as &$m) {
            $m['profit_minor'] = $m['revenue_minor'] - $m['cost_minor'];
        }
        unset($m);

        return array_values($out);
    }

    /** @return array{0: string, 1: string} */
    private function storeReceipt(UploadedFile $file): array
    {
        $ext = mb_strtolower($file->getClientOriginalExtension());
        $size = (int) $file->getSize();
        if (! in_array($ext, ['jpg', 'jpeg', 'png', 'pdf'], true) || $size <= 0 || $size > self::MAX_RECEIPT_BYTES) {
            throw new PermissionException('Upload a JPG, PNG or PDF of at most 5 MB.');
        }
        $path = $file->storeAs('receipts', Str::uuid().'.'.$ext, 'tenant');
        if ($path === false) {
            throw new PermissionException('The file could not be saved.');
        }

        return [$path, mb_substr($file->getClientOriginalName(), 0, 190)];
    }
}
