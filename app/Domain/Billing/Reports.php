<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use Illuminate\Support\Facades\DB;
use stdClass;

/** Money reports built from the ledger and the billing tables (docs/10 §১২). Read only. */
final class Reports
{
    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly BusinessClock $clock,
    ) {}

    /**
     * Income side of the books for a date range: what was earned, taxed, discounted, written off and collected.
     *
     * @return array{from: string, to: string, lines: array<string, int>, collected: array<int, array<string, mixed>>}
     */
    public function income(int $actorId, string $from, string $to): array
    {
        $this->authorizer->ensure($actorId, 'reports.financial', readOnly: true);
        $this->assertRange($from, $to);
        $db = DB::connection('tenant');
        $sum = fn (string $code, string $side): int => (int) $db->table('journal_lines')->join('journals', 'journals.id', '=', 'journal_lines.journal_id')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'journal_lines.account_id')->where('ledger_accounts.code', $code)
            ->whereBetween('journals.business_date', [$from, $to])->sum($side === 'credit' ? 'credit_minor' : 'debit_minor');
        $lines = [
            'subscription_revenue' => $sum('REVENUE_SUBSCRIPTION', 'credit'),
            'connection_fee_revenue' => $sum('REVENUE_CONNECTION_FEE', 'credit'),
            'late_fee_revenue' => $sum('LATE_FEE_REVENUE', 'credit'),
            'bad_debt_recovered' => $sum('BAD_DEBT_RECOVERED', 'credit'),
            'discounts_given' => $sum('DISCOUNT_GIVEN', 'debit'),
            'written_off' => $sum('WRITE_OFF_EXPENSE', 'debit'),
            'vat_collected' => $sum('VAT_PAYABLE', 'credit') - $sum('VAT_PAYABLE', 'debit'),
            'advance_unearned_added' => $sum('UNEARNED_REVENUE', 'credit') - $sum('UNEARNED_REVENUE', 'debit'),
        ];
        $collected = $db->table('payments')->join('money_accounts', 'money_accounts.id', '=', 'payments.money_account_id')->where('payments.status', 'completed')
            ->whereBetween('payments.business_date', [$from, $to])->groupBy('payments.method', 'money_accounts.name')
            ->selectRaw('payments.method as method, money_accounts.name as account, COUNT(*) as count, SUM(payments.amount_minor) as amount_minor')->get()
            ->map(fn (stdClass $r): array => ['method' => $r->method, 'account' => $r->account, 'count' => (int) $r->count, 'amount_minor' => (int) $r->amount_minor])->all();

        return ['from' => $from, 'to' => $to, 'lines' => $lines, 'collected' => $collected];
    }

    /**
     * Who owes what, grouped by how late (days past due).
     *
     * @return array{buckets: array<string, int>, rows: array<int, array<string, mixed>>}
     */
    public function receivables(int $actorId): array
    {
        $this->authorizer->ensure($actorId, 'reports.financial', readOnly: true);
        $today = $this->clock->today();
        $buckets = ['current' => 0, 'd1_30' => 0, 'd31_60' => 0, 'd61_plus' => 0];
        $rows = [];
        $invoices = DB::connection('tenant')->table('invoices')->join('customers', 'customers.id', '=', 'invoices.customer_id')->whereIn('invoices.status', ['issued', 'partial'])
            ->get(['invoices.*', 'customers.code as code', 'customers.name as name']);
        foreach ($invoices as $i) {
            $owed = (int) $i->total_minor - (int) $i->paid_minor - (int) $i->credited_minor - (int) $i->written_off_minor;
            $late = (int) $today->diffInDays($this->clock->dateOf($i->due_date.' 00:00:00'), false) * -1;
            $bucket = $late <= 0 ? 'current' : ($late <= 30 ? 'd1_30' : ($late <= 60 ? 'd31_60' : 'd61_plus'));
            $buckets[$bucket] += $owed;
            $rows[(int) $i->customer_id] ??= ['customer_code' => $i->code, 'customer_name' => $i->name, 'owed_minor' => 0, 'oldest_due' => (string) $i->due_date];
            $rows[(int) $i->customer_id]['owed_minor'] += $owed;
            $rows[(int) $i->customer_id]['oldest_due'] = min($rows[(int) $i->customer_id]['oldest_due'], (string) $i->due_date);
        }
        usort($rows, fn (array $a, array $b): int => $b['owed_minor'] <=> $a['owed_minor']);

        return ['buckets' => $buckets, 'rows' => array_slice($rows, 0, 200)];
    }

    /**
     * A customer's account in date order with a running balance (positive = they owe).
     *
     * @return array{customer: array<string, mixed>, rows: array<int, array<string, mixed>>, balance_minor: int}
     */
    public function statement(int $actorId, string $customerCode): array
    {
        $this->authorizer->ensure($actorId, 'invoices.view', readOnly: true);
        $db = DB::connection('tenant');
        $c = $db->table('customers')->whereRaw('LOWER(code) = ?', [mb_strtolower(trim($customerCode))])->first() ?? throw new PermissionException('No customer with that code.');
        $events = [];
        foreach ($db->table('invoices')->where('customer_id', $c->id)->where('status', '!=', 'void')->get() as $i) {
            $events[] = ['date' => (string) $i->issue_date, 'sort' => 'a'.str_pad((string) $i->id, 10, '0', STR_PAD_LEFT), 'label' => "Invoice {$i->invoice_no}", 'delta' => (int) $i->total_minor];
            if ((int) $i->credited_minor > 0) {
                $events[] = ['date' => (string) $i->issue_date, 'sort' => 'b'.str_pad((string) $i->id, 10, '0', STR_PAD_LEFT), 'label' => "Credit note {$i->invoice_no}", 'delta' => -(int) $i->credited_minor];
            }
            if ((int) $i->written_off_minor > 0) {
                $events[] = ['date' => (string) $i->issue_date, 'sort' => 'c'.str_pad((string) $i->id, 10, '0', STR_PAD_LEFT), 'label' => "Written off {$i->invoice_no}", 'delta' => -(int) $i->written_off_minor];
            }
        }
        foreach ($db->table('payments')->where('customer_id', $c->id)->where('status', 'completed')->get() as $p) {
            $events[] = ['date' => (string) $p->business_date, 'sort' => 'p'.str_pad((string) $p->id, 10, '0', STR_PAD_LEFT), 'label' => "Payment {$p->receipt_no} ({$p->method})", 'delta' => -((int) $p->amount_minor + (int) $p->deduction_minor)];
        }
        usort($events, fn (array $a, array $b): int => [$a['date'], $a['sort']] <=> [$b['date'], $b['sort']]);
        $balance = 0;
        foreach ($events as &$e) {
            $balance += $e['delta'];
            $e['balance_minor'] = $balance;
        }
        unset($e);

        return ['customer' => ['code' => $c->code, 'name' => $c->name], 'rows' => $events, 'balance_minor' => $balance];
    }

    private function assertRange(string $from, string $to): void
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) !== 1 || preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) !== 1 || $from > $to) {
            throw new PermissionException('Pick a valid date range.');
        }
    }
}
