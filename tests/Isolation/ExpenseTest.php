<?php

declare(strict_types=1);

use App\Domain\Accounting\Expenses;
use App\Domain\Auth\Http\EnsureSessionIsValid;
use App\Domain\Auth\TenantUser;
use App\Domain\Auth\UserAdministration;
use App\Domain\Ledger\Dto\JournalData;
use App\Domain\Ledger\Dto\JournalLineData as L;
use App\Domain\Ledger\LedgerService;
use App\Domain\Ledger\Money;
use App\Domain\Payments\MoneyAccounts;
use App\Domain\Permissions\AccessDenied;
use App\Domain\Permissions\PermissionException;
use App\Domain\Permissions\StepUp;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

function exIn(Tenant $t, Closure $fn): mixed
{
    return app(TenantContext::class)->run($t->toCurrent(), $fn);
}

function exStaff(int $owner, string $email, string $role): int
{
    return app(UserAdministration::class)->create($owner, ucfirst($role), $email, $role, 'temporary-pass-123')['id'];
}

function exCategory(string $code): int
{
    return (int) DB::connection('tenant')->table('expense_categories')->where('code', $code)->value('id');
}

function exLedger(string $code): int
{
    $row = DB::connection('tenant')->table('journal_lines')->join('ledger_accounts', 'ledger_accounts.id', '=', 'journal_lines.account_id')->where('ledger_accounts.code', $code)
        ->selectRaw('COALESCE(SUM(debit_minor),0) as d, COALESCE(SUM(credit_minor),0) as c')->first();

    return (int) $row->d - (int) $row->c;
}

beforeEach(function () {
    config(['cache.default' => 'database']);
    app()->instance(ClockInterface::class, new MockClock('2026-12-09 04:00:00 UTC'));
    $this->t = app(TenantRegistrar::class)->register('EX', 'ex-a', new ProvisioningInput('Boss', 'boss@ex-a.test', Hash::make('correct-horse-battery')))->refresh();
    $this->owner = exIn($this->t, fn () => (int) TenantUser::query()->where('email', 'boss@ex-a.test')->value('id'));
    exIn($this->t, fn () => app(StepUp::class)->grant($this->owner));
    $this->drawer = exIn($this->t, fn () => app(MoneyAccounts::class)->create($this->owner, 'DRW', 'Office drawer', 'cash_drawer'));
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('posts an expense the owner enters straight to the ledger', function () {
    exIn($this->t, function () {
        $r = app(Expenses::class)->create($this->owner, exCategory('electricity'), 250_000, $this->drawer, '2026-12-08', 'DESCO', 'November bill');
        expect($r['status'])->toBe('approved')
            ->and(exLedger('OPERATING_EXPENSE'))->toBe(250_000)
            ->and(exLedger('CASH_ON_HAND'))->toBe(-250_000);
        $row = DB::connection('tenant')->table('expenses')->where('id', $r['id'])->first();
        expect($row->status)->toBe('approved')->and($row->journal_id)->not->toBeNull()->and($row->vendor)->toBe('DESCO');
    });
});

it('holds an expense above the entering person\'s limit until someone who may approve it does', function () {
    exIn($this->t, function () {
        $svc = app(Expenses::class);
        $acc = exStaff($this->owner, 'acc@ex-a.test', 'accountant'); // may approve up to ৳5,000
        $small = $svc->create($acc, exCategory('office'), 300_000, $this->drawer, '2026-12-09', null, null);
        $big = $svc->create($acc, exCategory('rent'), 2_000_000, $this->drawer, '2026-12-09', 'Landlord', null);
        expect($small['status'])->toBe('approved')->and($big['status'])->toBe('pending')
            ->and(exLedger('OPERATING_EXPENSE'))->toBe(300_000);

        expect(fn () => $svc->approve($acc, $big['id']))->toThrow(AccessDenied::class);
        $svc->approve($this->owner, $big['id'], 'Seen the agreement');
        expect(exLedger('OPERATING_EXPENSE'))->toBe(2_300_000);
        expect(fn () => $svc->approve($this->owner, $big['id']))->toThrow(PermissionException::class);
        expect($svc->list($this->owner, 'pending')['pending'])->toBe(0);
    });
});

it('rejects without touching the ledger, and a rejected expense cannot be approved later', function () {
    exIn($this->t, function () {
        $svc = app(Expenses::class);
        $acc = exStaff($this->owner, 'acc2@ex-a.test', 'accountant');
        $e = $svc->create($acc, exCategory('repair'), 900_000, $this->drawer, '2026-12-09', null, null);
        $svc->reject($this->owner, $e['id'], 'No bill');
        expect(exLedger('OPERATING_EXPENSE'))->toBe(0)
            ->and(fn () => $svc->approve($this->owner, $e['id']))->toThrow(PermissionException::class);
        expect(DB::connection('tenant')->table('expenses')->where('id', $e['id'])->value('status'))->toBe('rejected');
    });
});

it('cancels an approved expense by reversing the journal, never by deleting', function () {
    exIn($this->t, function () {
        $svc = app(Expenses::class);
        $e = $svc->create($this->owner, exCategory('transport'), 80_000, $this->drawer, '2026-12-09', null, null);
        $svc->void($this->owner, $e['id'], 'Entered twice');
        expect(exLedger('OPERATING_EXPENSE'))->toBe(0)->and(exLedger('CASH_ON_HAND'))->toBe(0)
            ->and(DB::connection('tenant')->table('expenses')->where('id', $e['id'])->value('status'))->toBe('void')
            ->and(fn () => $svc->void($this->owner, $e['id'], 'again'))->toThrow(PermissionException::class);
        $pending = exStaff($this->owner, 'acc3@ex-a.test', 'accountant');
        $p = $svc->create($pending, exCategory('rent'), 9_000_000, $this->drawer, '2026-12-09', null, null);
        expect(fn () => $svc->void($this->owner, $p['id'], 'x'))->toThrow(PermissionException::class);
    });
});

it('refuses bad input', function () {
    exIn($this->t, function () {
        $svc = app(Expenses::class);
        $cat = exCategory('other');
        expect(fn () => $svc->create($this->owner, $cat, 0, $this->drawer, '2026-12-09', null, null))->toThrow(PermissionException::class)
            ->and(fn () => $svc->create($this->owner, $cat, 100, $this->drawer, '2026-12-10', null, null))->toThrow(PermissionException::class)
            ->and(fn () => $svc->create($this->owner, $cat, 100, $this->drawer, '2026-13-45', null, null))->toThrow(PermissionException::class)
            ->and(fn () => $svc->create($this->owner, 99999, 100, $this->drawer, '2026-12-09', null, null))->toThrow(PermissionException::class)
            ->and(fn () => $svc->create($this->owner, $cat, 100, 99999, '2026-12-09', null, null))->toThrow(PermissionException::class);
        $bad = UploadedFile::fake()->create('virus.exe', 10);
        expect(fn () => $svc->create($this->owner, $cat, 100, $this->drawer, '2026-12-09', null, null, $bad))->toThrow(PermissionException::class);
        expect(DB::connection('tenant')->table('expenses')->count())->toBe(0);
    });
});

it('lets only people with the right enter expenses', function () {
    exIn($this->t, function () {
        $svc = app(Expenses::class);
        $op = exStaff($this->owner, 'op@ex-a.test', 'operator');
        expect(fn () => $svc->create($op, exCategory('other'), 100, $this->drawer, '2026-12-09', null, null))->toThrow(AccessDenied::class)
            ->and(fn () => $svc->list($op))->toThrow(AccessDenied::class)
            ->and(fn () => $svc->report($op, '2026-12-01', '2026-12-31'))->toThrow(AccessDenied::class);
    });
});

it('keeps and shows a receipt, and records who looked', function () {
    Storage::fake('tenant');
    exIn($this->t, function () {
        $svc = app(Expenses::class);
        $e = $svc->create($this->owner, exCategory('bandwidth'), 5_000_000, $this->drawer, '2026-12-09', 'IIG', null, UploadedFile::fake()->create('bill.pdf', 20, 'application/pdf'));
        $f = $svc->receipt($this->owner, $e['id']);
        expect($f['name'])->toBe('bill.pdf')->and(file_exists($f['path']))->toBeTrue();
        $none = $svc->create($this->owner, exCategory('other'), 100, $this->drawer, '2026-12-09', null, null);
        expect(fn () => $svc->receipt($this->owner, $none['id']))->toThrow(PermissionException::class);
        expect(DB::connection('tenant')->table('audit_logs')->where('action', 'expense.receipt_viewed')->count())->toBe(1);
    });
});

it('manages categories', function () {
    exIn($this->t, function () {
        $svc = app(Expenses::class);
        $svc->addCategory($this->owner, 'Guard salary');
        expect(fn () => $svc->addCategory($this->owner, 'Guard salary'))->toThrow(PermissionException::class);
        $id = (int) DB::connection('tenant')->table('expense_categories')->where('name', 'Guard salary')->value('id');
        $svc->toggleCategory($this->owner, $id);
        expect(array_column($svc->categories(), 'id'))->not->toContain($id);
        expect(fn () => $svc->create($this->owner, $id, 100, $this->drawer, '2026-12-09', null, null))->toThrow(PermissionException::class)
            ->and(fn () => $svc->toggleCategory($this->owner, exCategory('other')))->toThrow(PermissionException::class);
    });
});

it('works out spending by category and the profit for a range', function () {
    exIn($this->t, function () {
        $svc = app(Expenses::class);
        $svc->create($this->owner, exCategory('electricity'), 200_000, $this->drawer, '2026-12-02', null, null);
        $svc->create($this->owner, exCategory('electricity'), 100_000, $this->drawer, '2026-12-05', null, null);
        $svc->create($this->owner, exCategory('rent'), 400_000, $this->drawer, '2026-11-20', null, null);
        $cancelled = $svc->create($this->owner, exCategory('repair'), 50_000, $this->drawer, '2026-12-06', null, null);
        $svc->void($this->owner, $cancelled['id'], 'oops');
        // ৳20,000 of subscription income in December, ৳1,000 of it given back as a discount
        DB::connection('tenant')->transaction(function () {
            app(LedgerService::class)->post(new JournalData('manual', CarbonImmutable::parse('2026-12-04', 'Asia/Dhaka'), 'ex-income', [
                L::debit('CASH_ON_HAND', Money::ofMinor(1_900_000), 'money_account', $this->drawer), L::debit('DISCOUNT_GIVEN', Money::ofMinor(100_000)), L::credit('REVENUE_SUBSCRIPTION', Money::ofMinor(2_000_000)),
            ], null, null, 'income'));
        });

        $r = $svc->report($this->owner, '2026-12-01', '2026-12-31');
        expect($r['by_category'])->toHaveCount(1)->and($r['by_category'][0])->toMatchArray(['count' => 2, 'amount_minor' => 300_000])
            ->and($r['profit'])->toMatchArray(['revenue_minor' => 2_000_000, 'deductions_minor' => 100_000, 'running_costs_minor' => 300_000, 'profit_minor' => 1_600_000]);
        $all = $svc->report($this->owner, '2026-11-01', '2026-12-31');
        expect($all['profit']['running_costs_minor'])->toBe(700_000)->and($all['months'])->toHaveCount(2)->and($all['months'][0]['month'])->toBe('2026-11');
        expect(fn () => $svc->report($this->owner, '2026-12-31', '2026-12-01'))->toThrow(PermissionException::class);
    });
});

it('serves the expense page and saves an expense from it', function () {
    exIn($this->t, fn () => DB::connection('tenant')->table('users')->where('id', $this->owner)->update(['must_change_password' => false]));
    $owner = exIn($this->t, fn () => TenantUser::query()->findOrFail($this->owner));
    $session = [EnsureSessionIsValid::SESSION_TENANT => $this->t->uuid];
    $cat = exIn($this->t, fn () => exCategory('office'));

    $this->actingAs($owner)->withSession($session)->get('http://ex-a.isp.test/admin/expenses')->assertOk();
    $this->actingAs($owner)->withSession($session)->post('http://ex-a.isp.test/admin/expenses', [
        'category_id' => $cat, 'amount' => '125.50', 'money_account_id' => $this->drawer, 'expense_date' => '2026-12-09', 'vendor' => 'Stationery',
    ])->assertRedirect();
    expect(exIn($this->t, fn () => (int) DB::connection('tenant')->table('expenses')->value('amount_minor')))->toBe(12_550);
    $this->actingAs($owner)->withSession($session)->get('http://ex-a.isp.test/admin/expenses.csv?from=2026-12-01&to=2026-12-31')->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
});
