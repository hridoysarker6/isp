<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Domain\Billing\BusinessClock;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use App\Domain\Permissions\PermissionResolver;
use App\Domain\Permissions\ScopedQuery;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Figures and graph series behind the report pages and the owner dashboard. Read only.
 *
 * A limited user only sees the customers in their own zone/branch, and everything that hangs off a customer
 * (bills, payments, tickets) follows. Company-wide money (expenses, payroll) is shown only to someone who
 * is not limited.
 *
 * Every report has the same shape so one page can draw all of them. Money is always poisha.
 *
 * @phpstan-type Tile array{label: string, value: int, kind: string}
 * @phpstan-type Chart array{title: string, kind: string, names: list<string>, points: list<array{label: string, values: list<int>}>}
 * @phpstan-type Breakdown array{title: string, kind: string, rows: list<array{label: string, value: int}>}
 * @phpstan-type Table array{columns: list<array{label: string, kind: string}>, rows: list<list<int|string>>}
 * @phpstan-type Heatmap array{title: string, days: list<string>, values: list<list<int>>}
 * @phpstan-type Report array{tiles: list<Tile>, charts: list<Chart>, breakdowns: list<Breakdown>, table: Table, heatmap?: Heatmap}
 */
final class Analytics
{
    /** module => permissions needed, and whether it needs a user without a zone/branch limit */
    private const MODULES = [
        'customers' => [['reports.operational'], false],
        'billing' => [['reports.financial'], false],
        'payments' => [['reports.financial'], false],
        'tickets' => [['reports.operational'], false],
        'expenses' => [['reports.financial'], true],
        'payroll' => [['reports.financial', 'hr.salary.view'], true],
        'resellers' => [['reports.financial'], false],
        'collectors' => [['reports.financial'], false],
        'investments' => [['reports.financial'], true],
        'technicians' => [['reports.operational'], false],
    ];

    private const ASSET_NAMES = [
        'router' => 'Router', 'olt' => 'OLT', 'switch' => 'Switch', 'fiber' => 'Fiber', 'onu' => 'ONU', 'power' => 'Power or battery',
        'tools' => 'Tools', 'vehicle' => 'Vehicle', 'other' => 'Other',
    ];

    private const TABLE_LIMIT = 1000;

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly PermissionResolver $resolver,
        private readonly ScopedQuery $scoped,
        private readonly BusinessClock $clock,
    ) {}

    /** @return list<string> the reports this person may open */
    public function modules(int $actorId): array
    {
        return array_values(array_filter(array_keys(self::MODULES), fn (string $m): bool => $this->allowed($actorId, $m)));
    }

    /**
     * The last months at a glance, for the dashboard. A part the person may not see is null.
     *
     * @return array{money: Chart|null, growth: Chart|null, tickets: Chart|null}
     */
    public function overview(int $actorId, int $months = 6): array
    {
        $today = $this->clock->today();
        $from = $today->startOfMonth()->subMonths($months - 1)->toDateString();
        $to = $today->toDateString();
        $buckets = $this->buckets($from, $to, true);

        $money = null;
        if ($this->allowed($actorId, 'expenses')) {
            $collected = $this->series($this->payments($actorId, $from, $to, null), 'payments.business_date', 'payments.amount_minor - payments.refunded_minor', $buckets);
            $spent = $this->series($this->expenseQuery($from, $to), 'expenses.expense_date', 'expenses.amount_minor', $buckets);
            $paid = $this->series($this->paidRuns($from, $to), 'payroll_runs.paid_on', 'payroll_runs.total_net_minor', $buckets);
            $money = $this->chart('Collected and spent', 'money', ['Collected', 'Spent'], $buckets, [$collected, $this->add($spent, $paid)]);
        }

        $growth = $tickets = null;
        if ($this->allowed($actorId, 'customers')) {
            $joined = $this->series($this->customers($actorId, null)->whereBetween('customers.joined_at', [$from, $to.' 23:59:59']), 'customers.joined_at', '1', $buckets);
            $left = $this->series($this->customers($actorId, null)->whereBetween('customers.left_at', [$from, $to.' 23:59:59']), 'customers.left_at', '1', $buckets);
            $growth = $this->chart('Customers joined and left', 'number', ['Joined', 'Left'], $buckets, [$joined, $left]);
            $tickets = $this->ticketChart($actorId, $from, $to, null, $buckets);
        }

        return ['money' => $money, 'growth' => $growth, 'tickets' => $tickets];
    }

    /**
     * Today's figures for the dashboard tiles. A block the person may not see is null; everything follows their customer scope.
     *
     * @return array{
     *     customers: array{active: int, new_month: int, left_month: int, expired: int, expire_7: int, limited: int}|null,
     *     money: array{today: int, today_count: int, month: int, last_month: int, by_method: list<array{label: string, value: int}>, daily: Chart}|null,
     *     dues: array{outstanding: int, overdue_invoices: int}|null,
     *     tickets: array{open: int, assigned: int, opened_today: int}|null,
     *     recent_payments: list<array{customer: string, amount: int, method: string, at: string}>
     * }
     */
    public function glance(int $actorId): array
    {
        $today = $this->clock->today();
        $day = $today->toDateString();
        $monthStart = $today->startOfMonth()->toDateString();
        $db = DB::connection('tenant');

        $customers = null;
        if ($this->allowed($actorId, 'customers')) {
            $live = fn (): Builder => $this->ofCustomers($db->table('connections')->where('connections.status', 'active'), 'connections.customer_id', $actorId, null);
            $customers = [
                'active' => $this->customers($actorId, null)->where('customers.status', 'active')->count(),
                'new_month' => $this->customers($actorId, null)->where('customers.joined_at', '>=', $monthStart)->count(),
                'left_month' => $this->customers($actorId, null)->where('customers.left_at', '>=', $monthStart)->count(),
                'expired' => $live()->where('connections.expires_on', '<', $day)->distinct()->count('connections.customer_id'),
                'expire_7' => $live()->whereBetween('connections.expires_on', [$day, $today->addDays(7)->toDateString()])->distinct()->count('connections.customer_id'),
                'limited' => $live()->where('connections.service_level', '!=', 'full')->distinct()->count('connections.customer_id'),
            ];
        }

        $money = null;
        $recent = [];
        if ($this->allowed($actorId, 'payments')) {
            $net = 'payments.amount_minor - payments.refunded_minor';
            $lastMonthStart = $today->startOfMonth()->subMonth();
            // the same days of last month, so a mid-month comparison is fair
            $lastMonthTo = $lastMonthStart->addDays($today->day - 1)->min($lastMonthStart->endOfMonth())->toDateString();
            $from14 = $today->subDays(13)->toDateString();
            $days = $this->buckets($from14, $day, false);
            $money = [
                'today' => (int) $this->payments($actorId, $day, $day, null)->sum(DB::raw($net)),
                'today_count' => $this->payments($actorId, $day, $day, null)->count(),
                'month' => (int) $this->payments($actorId, $monthStart, $day, null)->sum(DB::raw($net)),
                'last_month' => (int) $this->payments($actorId, $lastMonthStart->toDateString(), $lastMonthTo, null)->sum(DB::raw($net)),
                'by_method' => array_values($this->payments($actorId, $monthStart, $day, null)->groupBy('payments.method')
                    ->selectRaw("payments.method as label, SUM({$net}) as value")->orderByDesc('value')->get()
                    ->map(fn (stdClass $r): array => ['label' => (string) $r->label, 'value' => (int) $r->value])->all()),
                'daily' => $this->chart('Collection, last 14 days', 'money', ['Collected'], $days, [
                    $this->series($this->payments($actorId, $from14, $day, null), 'payments.business_date', $net, $days),
                ]),
            ];
            $recent = array_values($this->ofCustomers($db->table('payments')->join('customers', 'customers.id', '=', 'payments.customer_id')
                ->where('payments.status', 'completed'), 'payments.customer_id', $actorId, null)
                ->orderByDesc('payments.id')->limit(6)
                ->get(['customers.name', 'payments.amount_minor', 'payments.method', 'payments.received_at'])
                ->map(fn (stdClass $r): array => ['customer' => (string) $r->name, 'amount' => (int) $r->amount_minor, 'method' => (string) $r->method, 'at' => (string) $r->received_at])->all());
        }

        $dues = null;
        if ($this->allowed($actorId, 'billing')) {
            $open = fn (): Builder => $this->ofCustomers($db->table('invoices')->whereIn('invoices.status', ['issued', 'partial']), 'invoices.customer_id', $actorId, null);
            $dues = [
                'outstanding' => (int) $open()->sum(DB::raw('invoices.total_minor - invoices.paid_minor')),
                'overdue_invoices' => $open()->where('invoices.due_date', '<', $day)->count(),
            ];
        }

        $tickets = null;
        if ($this->allowed($actorId, 'tickets')) {
            // created_at is UTC; the Dhaka day starts at 18:00 UTC the day before
            $dayStartUtc = CarbonImmutable::parse($day.' 00:00:00', BusinessClock::TIMEZONE)->utc()->format('Y-m-d H:i:s');
            $tickets = [
                'open' => $this->tickets($actorId, null)->where('tickets.status', 'open')->count(),
                'assigned' => $this->tickets($actorId, null)->where('tickets.status', 'assigned')->count(),
                'opened_today' => $this->tickets($actorId, null)->where('tickets.created_at', '>=', $dayStartUtc)->count(),
            ];
        }

        return ['customers' => $customers, 'money' => $money, 'dues' => $dues, 'tickets' => $tickets, 'recent_payments' => $recent];
    }

    /** @return Report */
    public function report(int $actorId, string $module, string $from, string $to, ?int $zoneId = null): array
    {
        if (! isset(self::MODULES[$module])) {
            throw new PermissionException('Unknown report.');
        }
        foreach (self::MODULES[$module][0] as $permission) {
            $this->authorizer->ensure($actorId, $permission, readOnly: true);
        }
        if (self::MODULES[$module][1] && ! $this->unlimited($actorId)) {
            throw new PermissionException('This report covers the whole company, so it needs access to every zone.');
        }
        $this->assertRange($from, $to);
        $monthly = CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 62;
        $buckets = $this->buckets($from, $to, $monthly);

        return match ($module) {
            'customers' => $this->customerReport($actorId, $from, $to, $zoneId, $buckets),
            'billing' => $this->billingReport($actorId, $from, $to, $zoneId, $buckets),
            'payments' => $this->paymentReport($actorId, $from, $to, $zoneId, $buckets),
            'tickets' => $this->ticketReport($actorId, $from, $to, $zoneId, $buckets),
            'expenses' => $this->expenseReport($from, $to, $buckets),
            'payroll' => $this->payrollReport($from, $to, $buckets),
            'resellers' => $this->resellerReport($actorId, $from, $to, $zoneId),
            'investments' => $this->investmentReport($from, $to, $zoneId, $buckets),
            'technicians' => $this->technicianReport($actorId, $from, $to, $zoneId, $buckets),
            default => $this->collectorReport($actorId, $from, $to, $zoneId, $buckets),
        };
    }

    /**
     * @param  array<string, string>  $buckets
     * @return Report
     */
    private function customerReport(int $actorId, string $from, string $to, ?int $zoneId, array $buckets): array
    {
        $all = fn (): Builder => $this->customers($actorId, $zoneId);
        $new = fn (): Builder => $all()->whereBetween('customers.joined_at', [$from, $to.' 23:59:59']);
        $left = $all()->whereBetween('customers.left_at', [$from, $to.' 23:59:59']);

        $rows = $new()->leftJoin('zones', 'zones.id', '=', 'customers.zone_id')->orderByDesc('customers.joined_at')->limit(self::TABLE_LIMIT)
            ->get(['customers.code', 'customers.name', 'zones.name as zone', 'customers.joined_at', 'customers.status'])
            ->map(fn (stdClass $r): array => [(string) $r->code, (string) $r->name, (string) ($r->zone ?? '—'), substr((string) $r->joined_at, 0, 10), (string) $r->status])->values()->all();

        return [
            'tiles' => [
                $this->tile('All customers', $all()->count()),
                $this->tile('Active now', $all()->where('customers.status', 'active')->count()),
                $this->tile('Joined in this period', $new()->count()),
                $this->tile('Left in this period', (clone $left)->count()),
            ],
            'charts' => [$this->chart('Customers joined and left', 'number', ['Joined', 'Left'], $buckets, [
                $this->series($new(), 'customers.joined_at', '1', $buckets),
                $this->series($left, 'customers.left_at', '1', $buckets),
            ])],
            'breakdowns' => [
                $this->breakdown('By status', 'number', $all(), 'customers.status', '1'),
                $this->breakdown('Active by zone', 'number', $all()->where('customers.status', 'active')->leftJoin('zones', 'zones.id', '=', 'customers.zone_id'), 'zones.name', '1'),
                $this->breakdown('Active connections by package', 'number', $all()->join('connections', 'connections.customer_id', '=', 'customers.id')
                    ->join('packages', 'packages.id', '=', 'connections.package_id')->where('connections.status', 'active'), 'packages.name', '1'),
            ],
            'table' => $this->table(['Code' => 'text', 'Name' => 'text', 'Zone' => 'text', 'Joined' => 'text', 'Status' => 'code'], $rows),
        ];
    }

    /**
     * @param  array<string, string>  $buckets
     * @return Report
     */
    private function billingReport(int $actorId, string $from, string $to, ?int $zoneId, array $buckets): array
    {
        $q = fn (): Builder => $this->ofCustomers(DB::connection('tenant')->table('invoices')->where('invoices.status', '!=', 'void')
            ->whereBetween('invoices.issue_date', [$from, $to]), 'invoices.customer_id', $actorId, $zoneId);
        $due = 'invoices.total_minor - invoices.paid_minor - invoices.credited_minor - invoices.written_off_minor';

        $rows = $q()->join('customers', 'customers.id', '=', 'invoices.customer_id')->orderByDesc('invoices.issue_date')->orderByDesc('invoices.id')->limit(self::TABLE_LIMIT)
            ->selectRaw('invoices.invoice_no, customers.name, invoices.issue_date, invoices.total_minor, invoices.paid_minor, ('.$due.') as due_minor, invoices.status')->get()
            ->map(fn (stdClass $r): array => [(string) $r->invoice_no, (string) $r->name, (string) $r->issue_date, (int) $r->total_minor, (int) $r->paid_minor, (int) $r->due_minor, (string) $r->status])->values()->all();

        return [
            'tiles' => [
                $this->tile('Billed', (int) $q()->sum('invoices.total_minor'), 'money'),
                $this->tile('Paid against these bills', (int) $q()->sum('invoices.paid_minor'), 'money'),
                $this->tile('Still due', (int) $q()->sum(DB::raw($due)), 'money'),
                $this->tile('Bills', $q()->count()),
            ],
            'charts' => [$this->chart('Billed and still due', 'money', ['Billed', 'Still due'], $buckets, [
                $this->series($q(), 'invoices.issue_date', 'invoices.total_minor', $buckets),
                $this->series($q(), 'invoices.issue_date', $due, $buckets),
            ])],
            'breakdowns' => [
                $this->breakdown('By status', 'money', $q(), 'invoices.status', 'invoices.total_minor'),
                $this->breakdown('Still due by zone', 'money', $q()->join('customers', 'customers.id', '=', 'invoices.customer_id')->leftJoin('zones', 'zones.id', '=', 'customers.zone_id'), 'zones.name', $due),
            ],
            'table' => $this->table(['Invoice' => 'text', 'Customer' => 'text', 'Date' => 'text', 'Billed' => 'money', 'Paid' => 'money', 'Due' => 'money', 'Status' => 'code'], $rows),
        ];
    }

    /**
     * @param  array<string, string>  $buckets
     * @return Report
     */
    private function paymentReport(int $actorId, string $from, string $to, ?int $zoneId, array $buckets): array
    {
        $q = fn (): Builder => $this->payments($actorId, $from, $to, $zoneId);
        $net = 'payments.amount_minor - payments.refunded_minor';

        $rows = $q()->join('customers', 'customers.id', '=', 'payments.customer_id')->orderByDesc('payments.business_date')->orderByDesc('payments.id')->limit(self::TABLE_LIMIT)
            ->get(['payments.receipt_no', 'customers.name', 'payments.business_date', 'payments.method', 'payments.channel', 'payments.amount_minor', 'payments.refunded_minor'])
            ->map(fn (stdClass $r): array => [(string) $r->receipt_no, (string) $r->name, (string) $r->business_date, (string) $r->method, (string) $r->channel, (int) $r->amount_minor, (int) $r->refunded_minor])->values()->all();

        return [
            'tiles' => [
                $this->tile('Collected (after refunds)', (int) $q()->sum(DB::raw($net)), 'money'),
                $this->tile('Refunded', (int) $q()->sum('payments.refunded_minor'), 'money'),
                $this->tile('Payments', $q()->count()),
            ],
            'charts' => [$this->chart('Money collected', 'money', ['Collected'], $buckets, [$this->series($q(), 'payments.business_date', $net, $buckets)])],
            'breakdowns' => [
                $this->breakdown('By method', 'money', $q(), 'payments.method', $net),
                $this->breakdown('By how it came in', 'money', $q(), 'payments.channel', $net),
                $this->breakdown('By zone', 'money', $q()->join('customers', 'customers.id', '=', 'payments.customer_id')->leftJoin('zones', 'zones.id', '=', 'customers.zone_id'), 'zones.name', $net),
            ],
            'table' => $this->table(['Receipt' => 'text', 'Customer' => 'text', 'Date' => 'text', 'Method' => 'code', 'Channel' => 'code', 'Amount' => 'money', 'Refunded' => 'money'], $rows),
        ];
    }

    /**
     * @param  array<string, string>  $buckets
     * @return Report
     */
    private function ticketReport(int $actorId, string $from, string $to, ?int $zoneId, array $buckets): array
    {
        $opened = fn (): Builder => $this->tickets($actorId, $zoneId)->whereBetween('tickets.created_at', [$from, $to.' 23:59:59']);
        $seconds = (int) $opened()->whereNotNull('tickets.closed_at')->avg(DB::raw('TIMESTAMPDIFF(SECOND, tickets.created_at, tickets.closed_at)'));

        $rows = $opened()->leftJoin('customers', 'customers.id', '=', 'tickets.customer_id')->leftJoin('users', 'users.id', '=', 'tickets.assigned_to')
            ->orderByDesc('tickets.id')->limit(self::TABLE_LIMIT)
            ->get(['tickets.ticket_no', 'customers.name as customer', 'tickets.subject', 'users.name as staff', 'tickets.created_at', 'tickets.closed_at', 'tickets.status'])
            ->map(fn (stdClass $r): array => [(string) $r->ticket_no, (string) ($r->customer ?? '—'), (string) $r->subject, (string) ($r->staff ?? '—'), substr((string) $r->created_at, 0, 10), substr((string) $r->closed_at, 0, 10), (string) $r->status])->values()->all();

        return [
            'tiles' => [
                $this->tile('Opened in this period', $opened()->count()),
                $this->tile('Of those, closed', $opened()->whereNotNull('tickets.closed_at')->count()),
                $this->tile('Open right now', $this->tickets($actorId, $zoneId)->whereNull('tickets.closed_at')->count()),
                $this->tile('Average hours to close', intdiv($seconds + 1800, 3600)),
            ],
            'charts' => [$this->ticketChart($actorId, $from, $to, $zoneId, $buckets)],
            'breakdowns' => [
                $this->breakdown('By kind of problem', 'number', $opened(), 'tickets.category', '1'),
                $this->breakdown('By zone', 'number', $opened()->leftJoin('zones', 'zones.id', '=', 'tickets.zone_id'), 'zones.name', '1'),
                $this->breakdown('By assigned staff', 'number', $opened()->leftJoin('users', 'users.id', '=', 'tickets.assigned_to'), 'users.name', '1'),
                $this->repeatCustomers($opened()),
            ],
            'heatmap' => $this->heatmap($opened()),
            'table' => $this->table(['Ticket' => 'text', 'Customer' => 'text', 'Subject' => 'text', 'Staff' => 'text', 'Opened' => 'text', 'Closed' => 'text', 'Status' => 'code'], $rows),
        ];
    }

    /**
     * @param  array<string, string>  $buckets
     * @return Report
     */
    private function expenseReport(string $from, string $to, array $buckets): array
    {
        $q = fn (): Builder => $this->expenseQuery($from, $to);
        $rows = $q()->join('expense_categories', 'expense_categories.id', '=', 'expenses.category_id')->orderByDesc('expenses.expense_date')->limit(self::TABLE_LIMIT)
            ->get(['expenses.expense_date', 'expense_categories.name as category', 'expenses.vendor', 'expenses.note', 'expenses.amount_minor'])
            ->map(fn (stdClass $r): array => [(string) $r->expense_date, (string) $r->category, (string) ($r->vendor ?? ''), (string) ($r->note ?? ''), (int) $r->amount_minor])->values()->all();

        return [
            'tiles' => [$this->tile('Spent', (int) $q()->sum('expenses.amount_minor'), 'money'), $this->tile('Entries', $q()->count())],
            'charts' => [$this->chart('Expenses', 'money', ['Spent'], $buckets, [$this->series($q(), 'expenses.expense_date', 'expenses.amount_minor', $buckets)])],
            'breakdowns' => [$this->breakdown('By category', 'money', $q()->join('expense_categories', 'expense_categories.id', '=', 'expenses.category_id'), 'expense_categories.name', 'expenses.amount_minor')],
            'table' => $this->table(['Date' => 'text', 'Category' => 'text', 'Paid to' => 'text', 'Note' => 'text', 'Amount' => 'money'], $rows),
        ];
    }

    /**
     * @param  array<string, string>  $buckets
     * @return Report
     */
    private function payrollReport(string $from, string $to, array $buckets): array
    {
        $q = fn (): Builder => $this->paidRuns($from, $to);
        $lines = fn (): Builder => $q()->join('payroll_lines', 'payroll_lines.run_id', '=', 'payroll_runs.id')->join('employees', 'employees.id', '=', 'payroll_lines.employee_id');
        $rows = $lines()->orderByDesc('payroll_runs.month')->orderBy('employees.name')->limit(self::TABLE_LIMIT)
            ->get(['payroll_runs.month', 'employees.name', 'employees.designation', 'payroll_lines.base_minor', 'payroll_lines.bonus_minor', 'payroll_lines.deduction_minor', 'payroll_lines.net_minor'])
            ->map(fn (stdClass $r): array => [(string) $r->month, (string) $r->name, (string) ($r->designation ?? ''), (int) $r->base_minor, (int) $r->bonus_minor, (int) $r->deduction_minor, (int) $r->net_minor])->values()->all();

        return [
            'tiles' => [$this->tile('Salary paid', (int) $q()->sum('payroll_runs.total_net_minor'), 'money'), $this->tile('Sheets paid', $q()->count())],
            'charts' => [$this->chart('Salary paid', 'money', ['Salary'], $buckets, [$this->series($q(), 'payroll_runs.paid_on', 'payroll_runs.total_net_minor', $buckets)])],
            'breakdowns' => [$this->breakdown('By designation', 'money', $lines(), 'employees.designation', 'payroll_lines.net_minor')],
            'table' => $this->table(['Month' => 'text', 'Name' => 'text', 'Designation' => 'text', 'Basic' => 'money', 'Bonus' => 'money', 'Deduction' => 'money', 'Paid' => 'money'], $rows),
        ];
    }

    /** @return Report */
    private function resellerReport(int $actorId, string $from, string $to, ?int $zoneId): array
    {
        $db = DB::connection('tenant');
        $customers = fn (): Builder => $this->customers($actorId, $zoneId)->whereNotNull('customers.reseller_id');
        $count = $customers()->groupBy('customers.reseller_id')->selectRaw('customers.reseller_id as id, COUNT(*) as n, SUM(customers.status = \'active\') as active')->get()->keyBy('id');
        $collected = $this->payments($actorId, $from, $to, $zoneId)->join('customers', 'customers.id', '=', 'payments.customer_id')->whereNotNull('customers.reseller_id')
            ->groupBy('customers.reseller_id')->selectRaw('customers.reseller_id as id, SUM(payments.amount_minor - payments.refunded_minor) as total')->pluck('total', 'id');

        $rows = [];
        foreach ($db->table('resellers')->orderBy('name')->get(['id', 'name', 'status']) as $r) {
            // a limited user only sees the resellers who have customers in their area
            if (! isset($count[$r->id]) && ! $this->unlimited($actorId)) {
                continue;
            }
            $rows[] = [(string) $r->name, (int) ($count[$r->id]->n ?? 0), (int) ($count[$r->id]->active ?? 0), (int) ($collected[$r->id] ?? 0), (string) $r->status];
        }

        return [
            'tiles' => [
                $this->tile('Resellers', count($rows)),
                $this->tile('Their customers', (int) array_sum(array_column($rows, 1))),
                $this->tile('Collected from their customers', (int) array_sum(array_column($rows, 3)), 'money'),
            ],
            'charts' => [],
            'breakdowns' => [
                $this->rank('Collected by reseller', 'money', array_column($rows, 3, 0)),
                $this->rank('Customers by reseller', 'number', array_column($rows, 1, 0)),
            ],
            'table' => $this->table(['Reseller' => 'text', 'Customers' => 'number', 'Active' => 'number', 'Collected' => 'money', 'Status' => 'code'], $rows),
        ];
    }

    /**
     * @param  array<string, string>  $buckets
     * @return Report
     */
    private function collectorReport(int $actorId, string $from, string $to, ?int $zoneId, array $buckets): array
    {
        $q = fn (): Builder => $this->payments($actorId, $from, $to, $zoneId)->where('payments.channel', 'collector');
        $rows = $q()->leftJoin('users', 'users.id', '=', 'payments.received_by')->groupBy('payments.received_by', 'users.name')
            ->selectRaw('users.name as name, COUNT(*) as n, COUNT(DISTINCT payments.customer_id) as customers, SUM(payments.amount_minor - payments.refunded_minor) as total')
            ->orderByDesc('total')->get()
            ->map(fn (stdClass $r): array => [(string) ($r->name ?? '—'), (int) $r->n, (int) $r->customers, (int) $r->total])->values()->all();

        return [
            'tiles' => [
                $this->tile('Collected by collectors', (int) array_sum(array_column($rows, 3)), 'money'),
                $this->tile('Payments', (int) array_sum(array_column($rows, 1))),
            ],
            'charts' => [$this->chart('Collected in the field', 'money', ['Collected'], $buckets, [$this->series($q(), 'payments.business_date', 'payments.amount_minor - payments.refunded_minor', $buckets)])],
            'breakdowns' => [$this->rank('By collector', 'money', array_column($rows, 3, 0))],
            'table' => $this->table(['Collector' => 'text', 'Payments' => 'number', 'Customers' => 'number', 'Collected' => 'money'], $rows),
        ];
    }

    /**
     * Customers who reported more than once in the period, worst first.
     *
     * @return Breakdown
     */
    private function repeatCustomers(Builder $tickets): array
    {
        $found = $tickets->join('customers', 'customers.id', '=', 'tickets.customer_id')->groupBy('customers.id', 'customers.name', 'customers.code')
            ->havingRaw('COUNT(*) > 1')->selectRaw('customers.name as name, customers.code as code, COUNT(*) as total')->get();
        $values = [];
        foreach ($found as $r) {
            $values[$r->name.' ('.$r->code.')'] = (int) $r->total;
        }
        arsort($values);
        $rows = [];
        foreach (array_slice($values, 0, 10, true) as $label => $value) {
            $rows[] = ['label' => (string) $label, 'value' => $value];
        }

        return ['title' => 'Customers with more than one ticket', 'kind' => 'number', 'rows' => $rows];
    }

    /**
     * When problems are reported: weekday (Saturday first) against hour, in Bangladesh time (UTC+6, no summer time).
     *
     * @return Heatmap
     */
    private function heatmap(Builder $tickets): array
    {
        $local = 'DATE_ADD(tickets.created_at, INTERVAL 6 HOUR)';
        $found = $tickets->groupByRaw('DAYOFWEEK('.$local.'), HOUR('.$local.')')
            ->selectRaw('DAYOFWEEK('.$local.') as day, HOUR('.$local.') as hour, COUNT(*) as total')->get();
        $values = array_fill(0, 7, array_fill(0, 24, 0));
        foreach ($found as $r) {
            // MySQL counts Sunday as 1 and Saturday as 7; Saturday is the first row here
            $values[(int) $r->day % 7][(int) $r->hour] = (int) $r->total;
        }

        return ['title' => 'When problems are reported', 'days' => ['Saturday', 'Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'], 'values' => array_values(array_map(array_values(...), $values))];
    }

    /**
     * @param  array<string, string>  $buckets
     * @return Report
     */
    private function investmentReport(string $from, string $to, ?int $zoneId, array $buckets): array
    {
        $q = function () use ($from, $to, $zoneId): Builder {
            $q = DB::connection('tenant')->table('investments')->where('investments.status', 'approved')->whereBetween('investments.purchase_date', [$from, $to]);

            return $zoneId === null ? $q : $q->where('investments.zone_id', $zoneId);
        };
        $rows = $q()->leftJoin('zones', 'zones.id', '=', 'investments.zone_id')->orderByDesc('investments.purchase_date')->limit(self::TABLE_LIMIT)
            ->get(['investments.purchase_date', 'investments.asset_type', 'investments.name', 'investments.quantity', 'investments.supplier', 'zones.name as zone', 'investments.amount_minor'])
            ->map(fn (stdClass $r): array => [(string) $r->purchase_date, self::ASSET_NAMES[$r->asset_type] ?? (string) $r->asset_type, (string) $r->name, (int) $r->quantity,
                (string) ($r->supplier ?? ''), (string) ($r->zone ?? '—'), (int) $r->amount_minor])->values()->all();

        $byKind = [];
        foreach ($q()->groupBy('investments.asset_type')->selectRaw('investments.asset_type as type, SUM(investments.amount_minor) as total')->get() as $r) {
            $byKind[self::ASSET_NAMES[$r->type] ?? (string) $r->type] = (int) $r->total;
        }

        return [
            'tiles' => [$this->tile('Invested', (int) $q()->sum('investments.amount_minor'), 'money'), $this->tile('Purchases', $q()->count())],
            'charts' => [$this->chart('Money invested', 'money', ['Invested'], $buckets, [$this->series($q(), 'investments.purchase_date', 'investments.amount_minor', $buckets)])],
            'breakdowns' => [
                $this->rank('By kind of equipment', 'money', $byKind),
                $this->breakdown('By zone', 'money', $q()->leftJoin('zones', 'zones.id', '=', 'investments.zone_id'), 'zones.name', 'investments.amount_minor'),
            ],
            'table' => $this->table(['Date' => 'text', 'Kind' => 'code', 'Name' => 'text', 'Quantity' => 'number', 'Supplier' => 'text', 'Zone' => 'text', 'Amount' => 'money'], $rows),
        ];
    }

    /**
     * Work of each technician: tickets given and finished, how fast, and equipment fitted.
     *
     * @param  array<string, string>  $buckets
     * @return Report
     */
    private function technicianReport(int $actorId, string $from, string $to, ?int $zoneId, array $buckets): array
    {
        $db = DB::connection('tenant');
        $end = $to.' 23:59:59';
        $closed = fn (): Builder => $this->tickets($actorId, $zoneId)->whereNotNull('tickets.assigned_to')->whereBetween('tickets.closed_at', [$from, $end]);
        $assigned = $this->tickets($actorId, $zoneId)->whereNotNull('tickets.assigned_to')->whereBetween('tickets.assigned_at', [$from, $end])
            ->groupBy('tickets.assigned_to')->selectRaw('tickets.assigned_to as id, COUNT(*) as total')->pluck('total', 'id');
        $done = $closed()->groupBy('tickets.assigned_to')
            ->selectRaw('tickets.assigned_to as id, COUNT(*) as total, AVG(TIMESTAMPDIFF(SECOND, tickets.created_at, tickets.closed_at)) as seconds')->get()->keyBy('id');
        $open = $this->tickets($actorId, $zoneId)->whereNotNull('tickets.assigned_to')->whereNull('tickets.closed_at')
            ->groupBy('tickets.assigned_to')->selectRaw('tickets.assigned_to as id, COUNT(*) as total')->pluck('total', 'id');
        $fitted = $this->ofCustomers($db->table('inventory_moves')->where('inventory_moves.kind', 'install')->whereBetween('inventory_moves.created_at', [$from, $end]), 'inventory_moves.customer_id', $actorId, $zoneId)
            ->whereNotNull('inventory_moves.holder_user_id')->groupBy('inventory_moves.holder_user_id')
            ->selectRaw('inventory_moves.holder_user_id as id, SUM(inventory_moves.units) as total')->pluck('total', 'id');

        // everyone with the technician role, plus anyone else who had ticket work
        $ids = $db->table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('roles.code', 'technician')->pluck('user_roles.user_id')
            ->merge($assigned->keys())->merge($done->keys())->merge($open->keys())->unique()->all();

        $rows = [];
        foreach ($db->table('users')->whereIn('id', $ids)->orderBy('name')->get(['id', 'name']) as $u) {
            $rows[] = [(string) $u->name, (int) ($assigned[$u->id] ?? 0), (int) ($done[$u->id]->total ?? 0), (int) ($open[$u->id] ?? 0),
                intdiv((int) ($done[$u->id]->seconds ?? 0) + 1800, 3600), (int) ($fitted[$u->id] ?? 0)];
        }

        return [
            'tiles' => [
                $this->tile('Technicians', count($rows)),
                $this->tile('Tickets finished', (int) array_sum(array_column($rows, 2))),
                $this->tile('Still open with them', (int) array_sum(array_column($rows, 3))),
                $this->tile('Equipment fitted', (int) array_sum(array_column($rows, 5))),
            ],
            'charts' => [$this->chart('Tickets finished', 'number', ['Closed'], $buckets, [$this->series($closed(), 'tickets.closed_at', '1', $buckets)])],
            'breakdowns' => [
                $this->rank('Finished by technician', 'number', array_column($rows, 2, 0)),
                $this->rank('Open by technician', 'number', array_column($rows, 3, 0)),
                $this->rank('Equipment fitted by technician', 'number', array_column($rows, 5, 0)),
            ],
            'table' => $this->table(['Technician' => 'text', 'Given' => 'number', 'Finished' => 'number', 'Open now' => 'number', 'Average hours to close' => 'number', 'Equipment fitted' => 'number'], $rows),
        ];
    }

    private function allowed(int $actorId, string $module): bool
    {
        [$permissions, $companyWide] = self::MODULES[$module];
        foreach ($permissions as $permission) {
            if (! $this->resolver->check($actorId, $permission, readOnly: true)->allowed()) {
                return false;
            }
        }

        return ! $companyWide || $this->unlimited($actorId);
    }

    private function unlimited(int $actorId): bool
    {
        foreach ($this->resolver->scopesFor($actorId, 'customers.view') as $scope) {
            if ($scope['type'] === 'all') {
                return true;
            }
        }

        return false;
    }

    /** Customers this person may see, optionally of one zone. */
    private function customers(int $actorId, ?int $zoneId): Builder
    {
        $q = $this->scoped->apply(DB::connection('tenant')->table('customers'), $actorId, 'customers.view', [
            'branch' => 'customers.branch_id', 'zone' => 'customers.zone_id', 'pop' => 'customers.pop_id',
            'reseller' => 'customers.reseller_id', 'own' => 'customers.created_by',
        ]);

        return $zoneId === null ? $q : $q->where('customers.zone_id', $zoneId);
    }

    /** Narrows a query to rows of those customers. */
    private function ofCustomers(Builder $query, string $column, int $actorId, ?int $zoneId): Builder
    {
        if ($zoneId === null && $this->unlimited($actorId)) {
            return $query;
        }

        return $query->whereIn($column, $this->customers($actorId, $zoneId)->select('customers.id'));
    }

    private function payments(int $actorId, string $from, string $to, ?int $zoneId): Builder
    {
        return $this->ofCustomers(DB::connection('tenant')->table('payments')->where('payments.status', 'completed')
            ->whereBetween('payments.business_date', [$from, $to]), 'payments.customer_id', $actorId, $zoneId);
    }

    /** A ticket may have no customer (a line fault of an area), so it is narrowed by its zone. */
    private function tickets(int $actorId, ?int $zoneId): Builder
    {
        $q = DB::connection('tenant')->table('tickets');
        if (! $this->unlimited($actorId)) {
            $q->whereIn('tickets.customer_id', $this->customers($actorId, null)->select('customers.id'));
        }

        return $zoneId === null ? $q : $q->where('tickets.zone_id', $zoneId);
    }

    private function expenseQuery(string $from, string $to): Builder
    {
        return DB::connection('tenant')->table('expenses')->where('expenses.status', 'approved')->whereBetween('expenses.expense_date', [$from, $to]);
    }

    private function paidRuns(string $from, string $to): Builder
    {
        return DB::connection('tenant')->table('payroll_runs')->where('payroll_runs.status', 'paid')->whereBetween('payroll_runs.paid_on', [$from, $to]);
    }

    /**
     * @param  array<string, string>  $buckets
     * @return Chart
     */
    private function ticketChart(int $actorId, string $from, string $to, ?int $zoneId, array $buckets): array
    {
        $end = $to.' 23:59:59';

        return $this->chart('Tickets opened and closed', 'number', ['Opened', 'Closed'], $buckets, [
            $this->series($this->tickets($actorId, $zoneId)->whereBetween('tickets.created_at', [$from, $end]), 'tickets.created_at', '1', $buckets),
            $this->series($this->tickets($actorId, $zoneId)->whereBetween('tickets.closed_at', [$from, $end]), 'tickets.closed_at', '1', $buckets),
        ]);
    }

    /** @return array<string, string> bucket key => label, one per day or per month, none skipped */
    private function buckets(string $from, string $to, bool $monthly): array
    {
        $at = CarbonImmutable::parse($from);
        $at = $monthly ? $at->startOfMonth() : $at;
        $end = CarbonImmutable::parse($to);
        $out = [];
        while ($at <= $end) {
            $out[$at->format($monthly ? 'Y-m' : 'Y-m-d')] = $at->format($monthly ? 'Y-m' : 'm-d');
            $at = $monthly ? $at->addMonth() : $at->addDay();
        }

        return $out;
    }

    /**
     * The sum of an expression per bucket. $column and $expression are written in this class, never taken from input.
     *
     * @param  literal-string  $column
     * @param  literal-string  $expression
     * @param  array<string, string>  $buckets
     * @return list<int>
     */
    private function series(Builder $query, string $column, string $expression, array $buckets): array
    {
        // the first 7 characters of a date are its month, the first 10 its day
        $cut = strlen((string) array_key_first($buckets)) === 7 ? "LEFT({$column}, 7)" : "LEFT({$column}, 10)";
        $found = $query->groupByRaw($cut)->selectRaw("{$cut} as bucket, SUM({$expression}) as total")->pluck('total', 'bucket');

        return array_map(fn (string $key): int => (int) ($found[$key] ?? 0), array_map(strval(...), array_keys($buckets)));
    }

    /**
     * @param  list<int>  $a
     * @param  list<int>  $b
     * @return list<int>
     */
    private function add(array $a, array $b): array
    {
        return array_map(fn (int $x, int $y): int => $x + $y, $a, $b);
    }

    /**
     * @param  list<string>  $names
     * @param  array<string, string>  $buckets
     * @param  list<list<int>>  $series
     * @return Chart
     */
    private function chart(string $title, string $kind, array $names, array $buckets, array $series): array
    {
        $points = [];
        foreach (array_values($buckets) as $i => $label) {
            $points[] = ['label' => $label, 'values' => array_map(fn (array $s): int => $s[$i] ?? 0, $series)];
        }

        return ['title' => $title, 'kind' => $kind, 'names' => $names, 'points' => $points];
    }

    /**
     * @param  literal-string  $column
     * @param  literal-string  $expression
     * @return Breakdown
     */
    private function breakdown(string $title, string $kind, Builder $query, string $column, string $expression): array
    {
        $found = $query->groupBy($column)->selectRaw("{$column} as label, SUM({$expression}) as total")->get();
        $values = [];
        foreach ($found as $r) {
            $label = (string) ($r->label ?? '—');
            $values[$label] = ($values[$label] ?? 0) + (int) $r->total;
        }

        return $this->rank($title, $kind, $values);
    }

    /**
     * Biggest first; the long tail is added up so the picture stays readable.
     *
     * @param  array<int|string, mixed>  $values
     * @return Breakdown
     */
    private function rank(string $title, string $kind, array $values): array
    {
        $values = array_filter(array_map(intval(...), $values), fn (int $v): bool => $v > 0);
        arsort($values);
        $rows = [];
        foreach (array_slice($values, 0, 8, true) as $label => $value) {
            $rows[] = ['label' => (string) $label, 'value' => $value];
        }
        $rest = array_sum(array_slice($values, 8));
        if ($rest > 0) {
            $rows[] = ['label' => 'Everything else', 'value' => $rest];
        }

        return ['title' => $title, 'kind' => $kind, 'rows' => $rows];
    }

    /** @return Tile */
    private function tile(string $label, int $value, string $kind = 'number'): array
    {
        return ['label' => $label, 'value' => $value, 'kind' => $kind];
    }

    /**
     * @param  array<string, string>  $columns  label => kind (text | number | money | code)
     * @param  array<int, list<int|string>>  $rows
     * @return Table
     */
    private function table(array $columns, array $rows): array
    {
        $out = [];
        foreach ($columns as $label => $kind) {
            $out[] = ['label' => $label, 'kind' => $kind];
        }

        return ['columns' => $out, 'rows' => array_values($rows)];
    }

    private function assertRange(string $from, string $to): void
    {
        foreach ([$from, $to] as $date) {
            $d = CarbonImmutable::createFromFormat('!Y-m-d', $date);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1 || $d === null || $d->format('Y-m-d') !== $date) {
                throw new PermissionException('Pick a valid date range.');
            }
        }
        if ($from > $to || CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 1100) {
            throw new PermissionException('Pick a range of at most three years.');
        }
    }
}
