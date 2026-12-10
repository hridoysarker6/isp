<?php

declare(strict_types=1);

namespace App\Domain\Accounting;

use App\Domain\Billing\BusinessClock;
use App\Domain\Ledger\Dto\JournalData;
use App\Domain\Ledger\Dto\JournalLineData as L;
use App\Domain\Ledger\LedgerService;
use App\Domain\Ledger\Money;
use App\Domain\Payments\PaymentService;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use App\Domain\Permissions\PermissionResolver;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Staff pay: employees, advances, the monthly sheet, and paying it (docs/17 "কর্মচারী বেতন").
 * A sheet is built as a draft, adjusted line by line, and paid once: one journal, nothing half-paid.
 */
final class Payroll
{
    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly PermissionResolver $resolver,
        private readonly AuditLogger $audit,
        private readonly LedgerService $ledger,
        private readonly BusinessClock $clock,
    ) {}

    // ---- employees -------------------------------------------------------------------------------

    /** @param  array{name: string, phone?: ?string, designation?: ?string, user_id?: ?int, base_minor: int, allowance_minor?: int, deduction_minor?: int, joined_on: string}  $d */
    public function addEmployee(int $actorId, array $d): int
    {
        $this->authorizer->ensure($actorId, 'hr.employees.manage');
        $name = trim($d['name']);
        if ($name === '') {
            throw new PermissionException('Enter the employee\'s name.');
        }
        $pay = [(int) $d['base_minor'], (int) ($d['allowance_minor'] ?? 0), (int) ($d['deduction_minor'] ?? 0)];
        $this->assertPay(...$pay);
        $userId = $d['user_id'] ?? null;
        $db = DB::connection('tenant');
        if ($userId !== null) {
            if (! $db->table('users')->where('id', $userId)->exists()) {
                throw new PermissionException('No such staff login.');
            }
            if ($db->table('employees')->where('user_id', $userId)->where('status', 'active')->exists()) {
                throw new PermissionException('That login is already linked to another employee.');
            }
        }
        $id = (int) $db->table('employees')->insertGetId([
            'name' => mb_substr($name, 0, 120), 'phone' => $this->clean($d['phone'] ?? null, 20), 'designation' => $this->clean($d['designation'] ?? null, 80), 'user_id' => $userId,
            'base_minor' => $pay[0], 'allowance_minor' => $pay[1], 'deduction_minor' => $pay[2], 'joined_on' => $this->date($d['joined_on'])->toDateString(),
            'status' => 'active', 'created_at' => $this->clock->nowUtc(),
        ]);
        $this->audit->record($actorId, 'employee.added', 'allowed', 'employee', $id);

        return $id;
    }

    public function changePay(int $actorId, int $employeeId, int $baseMinor, int $allowanceMinor, int $deductionMinor): void
    {
        $this->authorizer->ensure($actorId, 'hr.employees.manage');
        $this->assertPay($baseMinor, $allowanceMinor, $deductionMinor);
        $e = $this->employee($employeeId);
        DB::connection('tenant')->table('employees')->where('id', $employeeId)->update(['base_minor' => $baseMinor, 'allowance_minor' => $allowanceMinor, 'deduction_minor' => $deductionMinor]);
        $this->audit->record($actorId, 'employee.pay_changed', 'allowed', 'employee', $employeeId, meta: ['from' => (int) $e->base_minor, 'to' => $baseMinor]);
    }

    /** Marks someone as having left. Money still owed back to the ISP stays on their advance record. */
    public function markLeft(int $actorId, int $employeeId, string $leftOn): void
    {
        $this->authorizer->ensure($actorId, 'hr.employees.manage');
        $e = $this->employee($employeeId);
        $day = $this->date($leftOn);
        if ($e->status !== 'active') {
            throw new PermissionException('This employee has already left.');
        }
        DB::connection('tenant')->table('employees')->where('id', $employeeId)->update(['status' => 'left', 'left_on' => $day->toDateString()]);
        $this->audit->record($actorId, 'employee.left', 'allowed', 'employee', $employeeId);
    }

    /** @return array{employees: list<array<string, mixed>>, can_see_pay: bool} */
    public function employees(int $actorId): array
    {
        $see = $this->resolver->check($actorId, 'hr.salary.view', readOnly: true)->allowed();
        if (! $see) {
            $this->authorizer->ensure($actorId, 'hr.employees.manage', readOnly: true);
        }
        $owed = DB::connection('tenant')->table('employee_advances')->whereColumn('recovered_minor', '<', 'amount_minor')
            ->groupBy('employee_id')->selectRaw('employee_id, SUM(amount_minor - recovered_minor) as owed')->pluck('owed', 'employee_id');
        $rows = DB::connection('tenant')->table('employees')->orderByRaw("status = 'active' DESC")->orderBy('name')->get()->map(fn (stdClass $e): array => [
            'id' => (int) $e->id, 'name' => (string) $e->name, 'phone' => $e->phone, 'designation' => $e->designation, 'user_id' => $e->user_id === null ? null : (int) $e->user_id,
            'status' => (string) $e->status, 'joined_on' => (string) $e->joined_on, 'left_on' => $e->left_on,
            'base_minor' => $see ? (int) $e->base_minor : null, 'allowance_minor' => $see ? (int) $e->allowance_minor : null, 'deduction_minor' => $see ? (int) $e->deduction_minor : null,
            'advance_owed_minor' => $see ? (int) ($owed[$e->id] ?? 0) : null,
        ])->all();

        return ['employees' => array_values($rows), 'can_see_pay' => $see];
    }

    // ---- advances --------------------------------------------------------------------------------

    public function giveAdvance(int $actorId, int $employeeId, int $amountMinor, int $installmentMinor, int $moneyAccountId, string $date, ?string $note): int
    {
        $this->authorizer->ensure($actorId, 'hr.salary.process');
        $e = $this->employee($employeeId);
        if ($e->status !== 'active') {
            throw new PermissionException('This employee has left.');
        }
        if ($amountMinor < 1 || $installmentMinor < 1 || $installmentMinor > $amountMinor) {
            throw new PermissionException('Enter the advance and how much to take back each month.');
        }
        $day = $this->date($date);
        if ($day->greaterThan($this->clock->today())) {
            throw new PermissionException('An advance cannot be dated in the future.');
        }
        $account = $this->account($moneyAccountId);

        return DB::connection('tenant')->transaction(function () use ($actorId, $employeeId, $amountMinor, $installmentMinor, $moneyAccountId, $day, $note, $account): int {
            $db = DB::connection('tenant');
            $id = (int) $db->table('employee_advances')->insertGetId([
                'employee_id' => $employeeId, 'amount_minor' => $amountMinor, 'installment_minor' => $installmentMinor, 'given_on' => $day->toDateString(),
                'money_account_id' => $moneyAccountId, 'note' => $this->clean($note, 255), 'created_by' => $actorId, 'created_at' => $this->clock->nowUtc(),
            ]);
            $jid = $this->ledger->post(new JournalData('salary_advance', $day, "salary-advance:{$id}", [
                L::debit('EMPLOYEE_ADVANCE', Money::ofMinor($amountMinor)),
                L::credit(PaymentService::LEDGER[$account->kind] ?? 'CASH_ON_HAND', Money::ofMinor($amountMinor), 'money_account', $moneyAccountId),
            ], 'employee_advance', $id, 'Advance to employee', $actorId))->id;
            $db->table('employee_advances')->where('id', $id)->update(['journal_id' => $jid]);
            $this->audit->record($actorId, 'employee.advance_given', 'allowed', 'employee', $employeeId, meta: ['amount_minor' => $amountMinor]);

            return $id;
        });
    }

    // ---- the monthly sheet -----------------------------------------------------------------------

    /** Builds the draft sheet for a month from today's employees and their open advances. */
    public function generate(int $actorId, string $month): int
    {
        $this->authorizer->ensure($actorId, 'hr.salary.process');
        $first = $this->month($month);
        $last = $first->endOfMonth();
        if ($first->greaterThan($this->clock->today())) {
            throw new PermissionException('That month has not started.');
        }

        return DB::connection('tenant')->transaction(function () use ($actorId, $month, $first, $last): int {
            $db = DB::connection('tenant');
            if ($db->table('payroll_runs')->where('month', $month)->exists()) {
                throw new PermissionException('There is already a sheet for that month.');
            }
            $runId = (int) $db->table('payroll_runs')->insertGetId(['month' => $month, 'status' => 'draft', 'created_by' => $actorId, 'created_at' => $this->clock->nowUtc()]);
            $people = $db->table('employees')->where('joined_on', '<=', $last->toDateString())
                ->where(fn ($q) => $q->whereNull('left_on')->orWhere('left_on', '>=', $first->toDateString()))->orderBy('name')->get();
            foreach ($people as $e) {
                $recovery = $this->openAdvances($db, (int) $e->id)['installment'];
                $gross = (int) $e->base_minor + (int) $e->allowance_minor - (int) $e->deduction_minor;
                $recovery = max(0, min($recovery, $gross));
                $db->table('payroll_lines')->insert([
                    'run_id' => $runId, 'employee_id' => $e->id, 'base_minor' => $e->base_minor, 'allowance_minor' => $e->allowance_minor, 'bonus_minor' => 0,
                    'deduction_minor' => $e->deduction_minor, 'advance_recovery_minor' => $recovery, 'net_minor' => $gross - $recovery,
                ]);
            }
            $this->retotal($runId);
            $this->audit->record($actorId, 'payroll.generated', 'allowed', 'payroll_run', $runId, meta: ['month' => $month]);

            return $runId;
        });
    }

    /** Adjusts one line of a draft sheet (a bonus, a fine, taking back less advance this month). */
    public function adjust(int $actorId, int $runId, int $employeeId, int $bonusMinor, int $deductionMinor, int $recoveryMinor, ?string $note): void
    {
        $this->authorizer->ensure($actorId, 'hr.salary.process');
        DB::connection('tenant')->transaction(function () use ($runId, $employeeId, $bonusMinor, $deductionMinor, $recoveryMinor, $note): void {
            $db = DB::connection('tenant');
            $run = $this->run($runId, true);
            if ($run->status !== 'draft') {
                throw new PermissionException('A paid sheet cannot be changed.');
            }
            $line = $db->table('payroll_lines')->where('run_id', $runId)->where('employee_id', $employeeId)->first() ?? throw new PermissionException('That employee is not on this sheet.');
            if ($bonusMinor < 0 || $deductionMinor < 0 || $recoveryMinor < 0) {
                throw new PermissionException('Amounts cannot be negative.');
            }
            if ($recoveryMinor > $this->openAdvances($db, $employeeId)['owed']) {
                throw new PermissionException('That is more than the employee still owes.');
            }
            $net = (int) $line->base_minor + (int) $line->allowance_minor + $bonusMinor - $deductionMinor - $recoveryMinor;
            if ($net < 0) {
                throw new PermissionException('The employee would be paid a negative amount.');
            }
            $db->table('payroll_lines')->where('id', $line->id)->update(['bonus_minor' => $bonusMinor, 'deduction_minor' => $deductionMinor, 'advance_recovery_minor' => $recoveryMinor, 'net_minor' => $net, 'note' => $this->clean($note, 255)]);
            $this->retotal($runId);
        });
    }

    /** Throws away a draft sheet so it can be built again. */
    public function discard(int $actorId, int $runId): void
    {
        $this->authorizer->ensure($actorId, 'hr.salary.process');
        DB::connection('tenant')->transaction(function () use ($actorId, $runId): void {
            $run = $this->run($runId, true);
            if ($run->status !== 'draft') {
                throw new PermissionException('A paid sheet cannot be removed.');
            }
            DB::connection('tenant')->table('payroll_lines')->where('run_id', $runId)->delete();
            DB::connection('tenant')->table('payroll_runs')->where('id', $runId)->delete();
            $this->audit->record($actorId, 'payroll.discarded', 'allowed', 'payroll_run', $runId, meta: ['month' => $run->month]);
        });
    }

    /** Pays the whole sheet from one account: one journal, advances taken back oldest first. */
    public function pay(int $actorId, int $runId, int $moneyAccountId, string $paidOn): void
    {
        $this->authorizer->ensure($actorId, 'hr.salary.process');
        $day = $this->date($paidOn);
        if ($day->greaterThan($this->clock->today())) {
            throw new PermissionException('A payment cannot be dated in the future.');
        }
        $account = $this->account($moneyAccountId);
        DB::connection('tenant')->transaction(function () use ($actorId, $runId, $moneyAccountId, $day, $account): void {
            $db = DB::connection('tenant');
            $run = $this->run($runId, true);
            if ($run->status !== 'draft') {
                throw new PermissionException('This sheet is already paid.');
            }
            $lines = $db->table('payroll_lines')->where('run_id', $runId)->get();
            $net = (int) $lines->sum('net_minor');
            $recovered = (int) $lines->sum('advance_recovery_minor');
            if ($lines->isEmpty() || $net + $recovered < 1) {
                throw new PermissionException('There is nothing to pay on this sheet.');
            }
            foreach ($lines as $l) {
                $this->recover($db, (int) $l->employee_id, (int) $l->advance_recovery_minor);
            }
            $legs = [L::debit('SALARY_EXPENSE', Money::ofMinor($net + $recovered))];
            if ($net > 0) {
                $legs[] = L::credit(PaymentService::LEDGER[$account->kind] ?? 'CASH_ON_HAND', Money::ofMinor($net), 'money_account', $moneyAccountId);
            }
            if ($recovered > 0) {
                $legs[] = L::credit('EMPLOYEE_ADVANCE', Money::ofMinor($recovered));
            }
            $jid = $this->ledger->post(new JournalData('payroll', $day, "payroll:{$runId}", $legs, 'payroll_run', $runId, 'Salary '.$run->month, $actorId))->id;
            $db->table('payroll_runs')->where('id', $runId)->update(['status' => 'paid', 'money_account_id' => $moneyAccountId, 'paid_on' => $day->toDateString(), 'journal_id' => $jid, 'paid_by' => $actorId]);
            $this->audit->record($actorId, 'payroll.paid', 'allowed', 'payroll_run', $runId, meta: ['month' => $run->month, 'net_minor' => $net, 'recovered_minor' => $recovered]);
        });
    }

    /** @return array{runs: list<array<string, mixed>>} */
    public function runs(int $actorId): array
    {
        $this->authorizer->ensure($actorId, 'hr.salary.view', readOnly: true);
        $rows = DB::connection('tenant')->table('payroll_runs')->orderByDesc('month')->limit(24)->get()->map(fn (stdClass $r): array => [
            'id' => (int) $r->id, 'month' => (string) $r->month, 'status' => (string) $r->status, 'total_net_minor' => (int) $r->total_net_minor,
            'total_recovered_minor' => (int) $r->total_recovered_minor, 'paid_on' => $r->paid_on,
        ])->all();

        return ['runs' => array_values($rows)];
    }

    /** @return array{run: array<string, mixed>, lines: list<array<string, mixed>>} */
    public function sheet(int $actorId, int $runId): array
    {
        $this->authorizer->ensure($actorId, 'hr.salary.view', readOnly: true);
        $run = $this->run($runId);
        $lines = DB::connection('tenant')->table('payroll_lines')->join('employees', 'employees.id', '=', 'payroll_lines.employee_id')->where('run_id', $runId)->orderBy('employees.name')
            ->get(['payroll_lines.*', 'employees.name as name', 'employees.designation as designation'])->map(fn (stdClass $l): array => [
                'employee_id' => (int) $l->employee_id, 'name' => (string) $l->name, 'designation' => $l->designation, 'base_minor' => (int) $l->base_minor, 'allowance_minor' => (int) $l->allowance_minor,
                'bonus_minor' => (int) $l->bonus_minor, 'deduction_minor' => (int) $l->deduction_minor, 'advance_recovery_minor' => (int) $l->advance_recovery_minor, 'net_minor' => (int) $l->net_minor, 'note' => $l->note,
            ])->all();

        return ['run' => ['id' => (int) $run->id, 'month' => (string) $run->month, 'status' => (string) $run->status, 'total_net_minor' => (int) $run->total_net_minor,
            'total_recovered_minor' => (int) $run->total_recovered_minor, 'paid_on' => $run->paid_on], 'lines' => array_values($lines)];
    }

    /**
     * One person's pay slip for a month; a paid sheet only.
     *
     * @return array<string, mixed>
     */
    public function payslip(int $actorId, int $runId, int $employeeId): array
    {
        $this->authorizer->ensure($actorId, 'hr.salary.view', readOnly: true);
        $run = $this->run($runId);
        $l = DB::connection('tenant')->table('payroll_lines')->join('employees', 'employees.id', '=', 'payroll_lines.employee_id')->where('run_id', $runId)->where('employee_id', $employeeId)
            ->first(['payroll_lines.*', 'employees.name as name', 'employees.designation as designation']) ?? throw new PermissionException('That employee is not on this sheet.');
        if ($run->status !== 'paid') {
            throw new PermissionException('A pay slip is made once the sheet is paid.');
        }
        $this->audit->record($actorId, 'payroll.payslip_viewed', 'allowed', 'employee', $employeeId, meta: ['month' => $run->month]);

        return ['month' => (string) $run->month, 'paid_on' => (string) $run->paid_on, 'name' => (string) $l->name, 'designation' => $l->designation, 'base_minor' => (int) $l->base_minor,
            'allowance_minor' => (int) $l->allowance_minor, 'bonus_minor' => (int) $l->bonus_minor, 'deduction_minor' => (int) $l->deduction_minor,
            'advance_recovery_minor' => (int) $l->advance_recovery_minor, 'net_minor' => (int) $l->net_minor];
    }

    // ---- internals -------------------------------------------------------------------------------

    /** @return array{owed: int, installment: int} */
    private function openAdvances(ConnectionInterface $db, int $employeeId): array
    {
        $rows = $db->table('employee_advances')->where('employee_id', $employeeId)->whereColumn('recovered_minor', '<', 'amount_minor')->orderBy('id')->get();
        $owed = 0;
        $installment = 0;
        foreach ($rows as $a) {
            $left = (int) $a->amount_minor - (int) $a->recovered_minor;
            $owed += $left;
            $installment += min($left, (int) $a->installment_minor);
        }

        return ['owed' => $owed, 'installment' => $installment];
    }

    /** Takes $amount back across the employee's open advances, oldest first. */
    private function recover(ConnectionInterface $db, int $employeeId, int $amount): void
    {
        foreach ($db->table('employee_advances')->where('employee_id', $employeeId)->whereColumn('recovered_minor', '<', 'amount_minor')->orderBy('id')->lockForUpdate()->get() as $a) {
            if ($amount <= 0) {
                break;
            }
            $take = min($amount, (int) $a->amount_minor - (int) $a->recovered_minor);
            $db->table('employee_advances')->where('id', $a->id)->increment('recovered_minor', $take);
            $amount -= $take;
        }
        if ($amount > 0) {
            throw new PermissionException('The advance recovery is more than the employee owes.');
        }
    }

    private function retotal(int $runId): void
    {
        $db = DB::connection('tenant');
        $db->table('payroll_runs')->where('id', $runId)->update([
            'total_net_minor' => (int) $db->table('payroll_lines')->where('run_id', $runId)->sum('net_minor'),
            'total_recovered_minor' => (int) $db->table('payroll_lines')->where('run_id', $runId)->sum('advance_recovery_minor'),
        ]);
    }

    private function run(int $runId, bool $lock = false): stdClass
    {
        $q = DB::connection('tenant')->table('payroll_runs')->where('id', $runId);

        return ($lock ? $q->lockForUpdate() : $q)->first() ?? throw new PermissionException('Unknown salary sheet.');
    }

    private function employee(int $id): stdClass
    {
        return DB::connection('tenant')->table('employees')->where('id', $id)->first() ?? throw new PermissionException('Unknown employee.');
    }

    private function account(int $id): stdClass
    {
        return DB::connection('tenant')->table('money_accounts')->where('id', $id)->where('is_active', true)->first() ?? throw new PermissionException('Pick the account the money is paid from.');
    }

    private function assertPay(int $base, int $allowance, int $deduction): void
    {
        if ($base < 0 || $allowance < 0 || $deduction < 0 || $base + $allowance - $deduction < 0 || $base > 100_000_000_00) {
            throw new PermissionException('Check the salary amounts.');
        }
    }

    private function clean(?string $v, int $max): ?string
    {
        return $v === null || trim($v) === '' ? null : mb_substr(trim($v), 0, $max);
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

    private function month(string $value): CarbonImmutable
    {
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value) !== 1) {
            throw new PermissionException('Pick a valid month.');
        }

        return $this->date($value.'-01');
    }
}
