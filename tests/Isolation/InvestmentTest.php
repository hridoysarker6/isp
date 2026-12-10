<?php

declare(strict_types=1);

use App\Domain\Accounting\Expenses;
use App\Domain\Accounting\Investments;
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

function ivIn(Tenant $t, Closure $fn): mixed
{
    return app(TenantContext::class)->run($t->toCurrent(), $fn);
}

function ivLedger(string $code): int
{
    $row = DB::connection('tenant')->table('journal_lines')->join('ledger_accounts', 'ledger_accounts.id', '=', 'journal_lines.account_id')->where('ledger_accounts.code', $code)
        ->selectRaw('COALESCE(SUM(debit_minor),0) as d, COALESCE(SUM(credit_minor),0) as c')->first();

    return (int) $row->d - (int) $row->c;
}

/** @return array{zone: int, pop: int} */
function ivZone(string $code): array
{
    $db = DB::connection('tenant');
    $branch = (int) ($db->table('branches')->value('id') ?? $db->table('branches')->insertGetId(['code' => 'B'.$code, 'name' => 'Main', 'created_at' => now(), 'updated_at' => now()]));
    $zone = (int) $db->table('zones')->insertGetId(['branch_id' => $branch, 'code' => $code, 'name' => 'Zone '.$code, 'created_at' => now(), 'updated_at' => now()]);
    $pop = (int) $db->table('pops')->insertGetId(['zone_id' => $zone, 'name' => 'POP '.$code, 'created_at' => now(), 'updated_at' => now()]);

    return ['zone' => $zone, 'pop' => $pop];
}

beforeEach(function () {
    config(['cache.default' => 'database']);
    app()->instance(ClockInterface::class, new MockClock('2026-12-09 04:00:00 UTC'));
    $this->t = app(TenantRegistrar::class)->register('IV', 'iv-a', new ProvisioningInput('Boss', 'boss@iv-a.test', Hash::make('correct-horse-battery')))->refresh();
    $this->owner = ivIn($this->t, fn () => (int) TenantUser::query()->where('email', 'boss@iv-a.test')->value('id'));
    ivIn($this->t, fn () => app(StepUp::class)->grant($this->owner));
    $this->bank = ivIn($this->t, fn () => app(MoneyAccounts::class)->create($this->owner, 'BNK', 'City bank', 'bank'));
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('books equipment as an asset, not a running cost', function () {
    ivIn($this->t, function () {
        $z = ivZone('N1');
        $r = app(Investments::class)->create($this->owner, 'olt', 'Huawei 8-port OLT', 2, 4_000_000, $this->bank, '2026-12-08', 'Netcom', null, $z['pop'], null, null);
        expect($r['status'])->toBe('approved')
            ->and(ivLedger('FIXED_ASSETS'))->toBe(4_000_000)
            ->and(ivLedger('BANK'))->toBe(-4_000_000)
            ->and(ivLedger('OPERATING_EXPENSE'))->toBe(0);
        $row = DB::connection('tenant')->table('investments')->where('id', $r['id'])->first();
        expect((int) $row->zone_id)->toBe($z['zone']); // the zone follows the POP
        $report = app(Expenses::class)->report($this->owner, '2026-12-01', '2026-12-31');
        expect($report['profit']['running_costs_minor'])->toBe(0);
    });
});

it('holds a purchase above the entering person\'s limit until someone who may approves it', function () {
    ivIn($this->t, function () {
        $svc = app(Investments::class);
        $acc = app(UserAdministration::class)->create($this->owner, 'Acc', 'acc@iv-a.test', 'accountant', 'temporary-pass-123')['id'];
        $big = $svc->create($acc, 'router', 'CCR2004', 1, 9_000_000, $this->bank, '2026-12-09', null, null, null, null, null);
        expect($big['status'])->toBe('pending')->and(ivLedger('FIXED_ASSETS'))->toBe(0)
            ->and(fn () => $svc->approve($acc, $big['id']))->toThrow(AccessDenied::class);
        $svc->approve($this->owner, $big['id'], 'Quote checked');
        expect(ivLedger('FIXED_ASSETS'))->toBe(9_000_000)
            ->and(fn () => $svc->approve($this->owner, $big['id']))->toThrow(PermissionException::class);
        $other = $svc->create($acc, 'switch', 'Switch', 1, 9_000_000, $this->bank, '2026-12-09', null, null, null, null, null);
        $svc->reject($this->owner, $other['id'], 'Too dear');
        expect(DB::connection('tenant')->table('investments')->where('id', $other['id'])->value('status'))->toBe('rejected')
            ->and(ivLedger('FIXED_ASSETS'))->toBe(9_000_000);
    });
});

it('cancels by reversing the journal, once', function () {
    ivIn($this->t, function () {
        $svc = app(Investments::class);
        $r = $svc->create($this->owner, 'fiber', '12-core fibre', 1, 1_500_000, $this->bank, '2026-12-09', null, null, null, null, null);
        $svc->void($this->owner, $r['id'], 'Entered twice');
        expect(ivLedger('FIXED_ASSETS'))->toBe(0)->and(ivLedger('BANK'))->toBe(0)
            ->and(fn () => $svc->void($this->owner, $r['id'], 'again'))->toThrow(PermissionException::class);
    });
});

it('refuses bad input and mismatched places', function () {
    ivIn($this->t, function () {
        $svc = app(Investments::class);
        $a = ivZone('A1');
        $b = ivZone('B1');
        expect(fn () => $svc->create($this->owner, 'rocket', 'x', 1, 100, $this->bank, '2026-12-09', null, null, null, null, null))->toThrow(PermissionException::class)
            ->and(fn () => $svc->create($this->owner, 'olt', '  ', 1, 100, $this->bank, '2026-12-09', null, null, null, null, null))->toThrow(PermissionException::class)
            ->and(fn () => $svc->create($this->owner, 'olt', 'x', 0, 100, $this->bank, '2026-12-09', null, null, null, null, null))->toThrow(PermissionException::class)
            ->and(fn () => $svc->create($this->owner, 'olt', 'x', 1, 0, $this->bank, '2026-12-09', null, null, null, null, null))->toThrow(PermissionException::class)
            ->and(fn () => $svc->create($this->owner, 'olt', 'x', 1, 100, $this->bank, '2026-12-10', null, null, null, null, null))->toThrow(PermissionException::class)
            ->and(fn () => $svc->create($this->owner, 'olt', 'x', 1, 100, 99999, '2026-12-09', null, null, null, null, null))->toThrow(PermissionException::class)
            ->and(fn () => $svc->create($this->owner, 'olt', 'x', 1, 100, $this->bank, '2026-12-09', null, $a['zone'], $b['pop'], null, null))->toThrow(PermissionException::class)
            ->and(fn () => $svc->create($this->owner, 'olt', 'x', 1, 100, $this->bank, '2026-12-09', null, 99999, null, null, null))->toThrow(PermissionException::class);
        expect(DB::connection('tenant')->table('investments')->count())->toBe(0);
    });
});

it('lets only people with the right enter or see purchases', function () {
    ivIn($this->t, function () {
        $svc = app(Investments::class);
        $op = app(UserAdministration::class)->create($this->owner, 'Op', 'op@iv-a.test', 'operator', 'temporary-pass-123')['id'];
        expect(fn () => $svc->create($op, 'olt', 'x', 1, 100, $this->bank, '2026-12-09', null, null, null, null, null))->toThrow(AccessDenied::class)
            ->and(fn () => $svc->list($op))->toThrow(AccessDenied::class)
            ->and(fn () => $svc->summary($op))->toThrow(AccessDenied::class);
    });
});

it('totals by kind and by zone, counting only approved purchases', function () {
    ivIn($this->t, function () {
        $svc = app(Investments::class);
        $a = ivZone('S1');
        $svc->create($this->owner, 'olt', 'OLT', 1, 3_000_000, $this->bank, '2026-12-01', null, $a['zone'], null, null, null);
        $svc->create($this->owner, 'onu', 'ONUs', 50, 1_000_000, $this->bank, '2026-12-05', null, $a['zone'], null, null, null);
        $svc->create($this->owner, 'tools', 'Splicer', 1, 500_000, $this->bank, '2026-12-06', null, null, null, null, null);
        $v = $svc->create($this->owner, 'tools', 'Mistake', 1, 700_000, $this->bank, '2026-12-06', null, null, null, null, null);
        $svc->void($this->owner, $v['id'], 'oops');

        $s = $svc->summary($this->owner);
        expect($s['total_minor'])->toBe(4_500_000);
        $types = array_column($s['by_type'], 'amount_minor', 'type');
        expect($types)->toBe(['olt' => 3_000_000, 'onu' => 1_000_000, 'tools' => 500_000]);
        $zone = collect($s['by_zone'])->firstWhere('zone', 'Zone S1');
        expect($zone['invested_minor'])->toBe(4_000_000)->and($zone['since'])->toBe('2026-12-01')->and($zone['collected_minor'])->toBe(0)->and($zone['recovered_pct'])->toBe(0);
        $none = collect($s['by_zone'])->firstWhere('zone', null);
        expect($none['collected_minor'])->toBeNull();
        expect($svc->list($this->owner, 'approved', 'onu')['rows'])->toHaveCount(1);
    });
});
