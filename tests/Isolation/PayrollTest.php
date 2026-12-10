<?php

declare(strict_types=1);

use App\Domain\Accounting\Expenses;
use App\Domain\Accounting\Payroll;
use App\Domain\Auth\Http\EnsureSessionIsValid;
use App\Domain\Auth\TenantUser;
use App\Domain\Auth\UserAdministration;
use App\Domain\Payments\MoneyAccounts;
use App\Domain\Permissions\AccessDenied;
use App\Domain\Permissions\PermissionException;
use App\Domain\Permissions\StepUp;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

function prIn(Tenant $t, Closure $fn): mixed
{
    return app(TenantContext::class)->run($t->toCurrent(), $fn);
}

/** Net debit balance of a ledger account. */
function prLedger(string $code): int
{
    $row = DB::connection('tenant')->table('journal_lines')->join('ledger_accounts', 'ledger_accounts.id', '=', 'journal_lines.account_id')->where('ledger_accounts.code', $code)
        ->selectRaw('COALESCE(SUM(debit_minor),0) as d, COALESCE(SUM(credit_minor),0) as c')->first();

    return (int) $row->d - (int) $row->c;
}

function prEmployee(int $owner, string $name, int $base, int $allowance = 0, int $deduction = 0, string $joined = '2026-01-01'): int
{
    return app(Payroll::class)->addEmployee($owner, ['name' => $name, 'base_minor' => $base, 'allowance_minor' => $allowance, 'deduction_minor' => $deduction, 'joined_on' => $joined]);
}

beforeEach(function () {
    config(['cache.default' => 'database']);
    app()->instance(ClockInterface::class, new MockClock('2026-12-09 04:00:00 UTC'));
    $this->t = app(TenantRegistrar::class)->register('PR', 'pr-a', new ProvisioningInput('Boss', 'boss@pr-a.test', Hash::make('correct-horse-battery')))->refresh();
    $this->owner = prIn($this->t, fn () => (int) TenantUser::query()->where('email', 'boss@pr-a.test')->value('id'));
    prIn($this->t, fn () => app(StepUp::class)->grant($this->owner));
    $this->drawer = prIn($this->t, fn () => app(MoneyAccounts::class)->create($this->owner, 'DRW', 'Office drawer', 'cash_drawer'));
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('builds a sheet from the employees and pays it as one journal', function () {
    prIn($this->t, function () {
        $p = app(Payroll::class);
        prEmployee($this->owner, 'Rahim', 1_500_000, 200_000, 50_000);   // 16,500.00 net
        prEmployee($this->owner, 'Karim', 1_000_000);                      // 10,000.00 net
        prEmployee($this->owner, 'NewJoiner', 900_000, 0, 0, '2027-01-05'); // not yet
        $run = $p->generate($this->owner, '2026-12');
        $sheet = $p->sheet($this->owner, $run);
        expect($sheet['lines'])->toHaveCount(2)->and($sheet['run']['total_net_minor'])->toBe(2_650_000)->and($sheet['run']['status'])->toBe('draft');

        $p->pay($this->owner, $run, $this->drawer, '2026-12-09');
        expect(prLedger('SALARY_EXPENSE'))->toBe(2_650_000)->and(prLedger('CASH_ON_HAND'))->toBe(-2_650_000);
        expect(fn () => $p->pay($this->owner, $run, $this->drawer, '2026-12-09'))->toThrow(PermissionException::class)
            ->and(fn () => $p->adjust($this->owner, $run, 1, 0, 0, 0, null))->toThrow(PermissionException::class)
            ->and(fn () => $p->discard($this->owner, $run))->toThrow(PermissionException::class)
            ->and(fn () => $p->generate($this->owner, '2026-12'))->toThrow(PermissionException::class);
    });
});

it('applies a bonus, a fine and an advance taken back, and keeps the books balanced', function () {
    prIn($this->t, function () {
        $p = app(Payroll::class);
        $a = prEmployee($this->owner, 'Rahim', 1_000_000);
        $p->giveAdvance($this->owner, $a, 300_000, 100_000, $this->drawer, '2026-12-01', 'Eid');
        expect(prLedger('EMPLOYEE_ADVANCE'))->toBe(300_000)->and(prLedger('CASH_ON_HAND'))->toBe(-300_000);

        $run = $p->generate($this->owner, '2026-12');
        $line = $p->sheet($this->owner, $run)['lines'][0];
        expect($line['advance_recovery_minor'])->toBe(100_000)->and($line['net_minor'])->toBe(900_000);

        $p->adjust($this->owner, $run, $a, 50_000, 20_000, 150_000, 'Overtime, late fine');
        expect($p->sheet($this->owner, $run)['lines'][0]['net_minor'])->toBe(880_000);
        $p->pay($this->owner, $run, $this->drawer, '2026-12-09');

        // salary cost = net paid + advance taken back; the advance asset shrinks by what was recovered
        expect(prLedger('SALARY_EXPENSE'))->toBe(1_030_000)->and(prLedger('EMPLOYEE_ADVANCE'))->toBe(150_000)->and(prLedger('CASH_ON_HAND'))->toBe(-300_000 - 880_000);
        $slip = $p->payslip($this->owner, $run, $a);
        expect($slip['net_minor'])->toBe(880_000)->and($slip['bonus_minor'])->toBe(50_000);
        expect($p->employees($this->owner)['employees'][0]['advance_owed_minor'])->toBe(150_000);
    });
});

it('takes the next installment next month and clears the advance', function () {
    prIn($this->t, function () {
        $p = app(Payroll::class);
        $a = prEmployee($this->owner, 'Rahim', 1_000_000);
        $p->giveAdvance($this->owner, $a, 150_000, 100_000, $this->drawer, '2026-10-01', null);
        foreach (['2026-10', '2026-11'] as $m) {
            $run = $p->generate($this->owner, $m);
            $p->pay($this->owner, $run, $this->drawer, '2026-12-09');
        }
        // 100,000 then the remaining 50,000
        expect(prLedger('EMPLOYEE_ADVANCE'))->toBe(0)->and($p->employees($this->owner)['employees'][0]['advance_owed_minor'])->toBe(0);
        $dec = $p->generate($this->owner, '2026-12');
        expect($p->sheet($this->owner, $dec)['lines'][0]['advance_recovery_minor'])->toBe(0);
    });
});

it('refuses wrong amounts and states', function () {
    prIn($this->t, function () {
        $p = app(Payroll::class);
        $a = prEmployee($this->owner, 'Rahim', 100_000);
        $run = $p->generate($this->owner, '2026-12');
        expect(fn () => $p->adjust($this->owner, $run, $a, 0, 0, 1, null))->toThrow(PermissionException::class)        // owes nothing
            ->and(fn () => $p->adjust($this->owner, $run, $a, 0, 200_000, 0, null))->toThrow(PermissionException::class) // negative pay
            ->and(fn () => $p->adjust($this->owner, $run, $a, -1, 0, 0, null))->toThrow(PermissionException::class)
            ->and(fn () => $p->generate($this->owner, '2027-02'))->toThrow(PermissionException::class)                    // future
            ->and(fn () => $p->generate($this->owner, '2026-13'))->toThrow(PermissionException::class)
            ->and(fn () => $p->giveAdvance($this->owner, $a, 100, 200, $this->drawer, '2026-12-01', null))->toThrow(PermissionException::class) // installment > advance
            ->and(fn () => $p->giveAdvance($this->owner, $a, 100, 50, $this->drawer, '2026-12-10', null))->toThrow(PermissionException::class)  // future
            ->and(fn () => $p->payslip($this->owner, $run, $a))->toThrow(PermissionException::class)                       // not paid yet
            ->and(fn () => prEmployee($this->owner, '  ', 1))->toThrow(PermissionException::class)
            ->and(fn () => $p->pay($this->owner, $run, 99999, '2026-12-09'))->toThrow(PermissionException::class);
        $p->discard($this->owner, $run);
        expect(DB::connection('tenant')->table('payroll_runs')->count())->toBe(0);
        $p->generate($this->owner, '2026-12'); // can be rebuilt
    });
});

it('leaves out someone who left before the month and stops advances to them', function () {
    prIn($this->t, function () {
        $p = app(Payroll::class);
        $gone = prEmployee($this->owner, 'Gone', 500_000);
        $p->markLeft($this->owner, $gone, '2026-10-31');
        expect(fn () => $p->giveAdvance($this->owner, $gone, 100, 100, $this->drawer, '2026-12-01', null))->toThrow(PermissionException::class)
            ->and(fn () => $p->markLeft($this->owner, $gone, '2026-10-31'))->toThrow(PermissionException::class);
        $oct = $p->generate($this->owner, '2026-10'); // still worked in October
        $dec = $p->generate($this->owner, '2026-12');
        expect($p->sheet($this->owner, $oct)['lines'])->toHaveCount(1)->and($p->sheet($this->owner, $dec)['lines'])->toHaveCount(0)
            ->and(fn () => $p->pay($this->owner, $dec, $this->drawer, '2026-12-09'))->toThrow(PermissionException::class);
    });
});

it('lets the accountant process pay but hides salaries from those without the right', function () {
    prIn($this->t, function () {
        $p = app(Payroll::class);
        prEmployee($this->owner, 'Rahim', 1_000_000);
        $acc = app(UserAdministration::class)->create($this->owner, 'Acc', 'acc@pr-a.test', 'accountant', 'temporary-pass-123')['id'];
        $sup = app(UserAdministration::class)->create($this->owner, 'Sup', 'sup@pr-a.test', 'support', 'temporary-pass-123')['id'];
        $run = $p->generate($acc, '2026-12');
        $p->pay($acc, $run, $this->drawer, '2026-12-09');
        expect(prLedger('SALARY_EXPENSE'))->toBe(1_000_000);
        expect(fn () => $p->employees($sup))->toThrow(AccessDenied::class)
            ->and(fn () => $p->runs($sup))->toThrow(AccessDenied::class)
            ->and(fn () => $p->generate($sup, '2026-11'))->toThrow(AccessDenied::class)
            ->and(fn () => $p->addEmployee($sup, ['name' => 'X', 'base_minor' => 1, 'joined_on' => '2026-01-01']))->toThrow(AccessDenied::class);
        expect($p->employees($acc)['can_see_pay'])->toBeTrue();
    });
});

it('shows salary in the profit and loss next to the other costs', function () {
    prIn($this->t, function () {
        $p = app(Payroll::class);
        prEmployee($this->owner, 'Rahim', 1_000_000);
        $p->pay($this->owner, $p->generate($this->owner, '2026-12'), $this->drawer, '2026-12-09');
        app(Expenses::class)->create($this->owner, (int) DB::connection('tenant')->table('expense_categories')->where('code', 'rent')->value('id'), 400_000, $this->drawer, '2026-12-03', null, null);
        $r = app(Expenses::class)->report($this->owner, '2026-12-01', '2026-12-31');
        expect($r['profit']['running_costs_minor'])->toBe(1_400_000)->and($r['profit']['profit_minor'])->toBe(-1_400_000)
            ->and($r['by_category'][0]['category'])->toBe('Salary (payroll)');
    });
});

it('serves the payroll pages and the pay slip', function () {
    prIn($this->t, function () {
        $p = app(Payroll::class);
        $e = prEmployee($this->owner, 'Rahim', 1_000_000);
        $this->run = $p->generate($this->owner, '2026-12');
        $this->emp = $e;
        DB::connection('tenant')->table('users')->where('id', $this->owner)->update(['must_change_password' => false]);
    });
    $owner = prIn($this->t, fn () => TenantUser::query()->findOrFail($this->owner));
    $s = [EnsureSessionIsValid::SESSION_TENANT => $this->t->uuid];
    $base = 'http://pr-a.isp.test/admin/payroll';

    $this->actingAs($owner)->withSession($s)->get($base)->assertOk();
    $this->actingAs($owner)->withSession($s)->get($base.'?run='.$this->run)->assertOk();
    $this->actingAs($owner)->withSession($s)->put("{$base}/runs/{$this->run}/lines/{$this->emp}", ['bonus' => 100, 'deduction' => 0, 'recovery' => 0])->assertRedirect();
    $this->actingAs($owner)->withSession($s)->post("{$base}/runs/{$this->run}/pay", ['money_account_id' => $this->drawer, 'paid_on' => '2026-12-09'])->assertRedirect();
    $this->actingAs($owner)->withSession($s)->get("{$base}/runs/{$this->run}/slip/{$this->emp}")->assertOk();
    $this->actingAs($owner)->withSession($s)->get("{$base}/runs/{$this->run}.csv")->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
    expect(prIn($this->t, fn () => prLedger('SALARY_EXPENSE')))->toBe(1_010_000);
});
