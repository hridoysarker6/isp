<?php

declare(strict_types=1);

use App\Domain\Auth\Http\EnsureSessionIsValid;
use App\Domain\Auth\TenantUser;
use App\Domain\Billing\Wallets;
use App\Domain\Core\Packages;
use App\Domain\Encryption\TenantCipher;
use App\Domain\Migration\FinancialCutover;
use App\Domain\Migration\ImportService;
use App\Domain\Migration\MigrationException;
use App\Domain\Migration\MigrationParity;
use App\Domain\Permissions\AccessDenied;
use App\Domain\Permissions\StepUp;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

function coIn(Tenant $t, Closure $fn): mixed
{
    return app(TenantContext::class)->run($t->toCurrent(), $fn);
}

/** @param list<list<string>> $rows */
function coCsv(array $rows): string
{
    $path = tempnam(sys_get_temp_dir(), 'cut');
    $h = fopen($path, 'w');
    foreach ($rows as $r) {
        fputcsv($h, $r);
    }
    fclose($h);

    return $path;
}

/** Uploads, checks and commits a file; returns the batch id. */
function coImport(int $owner, array $rows): int
{
    $svc = app(ImportService::class);
    $id = $svc->upload($owner, coCsv(array_merge([['ID', 'Customer Name', 'Mobile', 'Username', 'Package', 'Status', 'Due']], $rows)), 'old.csv');
    $svc->check($owner, $id);
    $svc->commit($owner, $id, allowPartial: true);

    return $id;
}

/** 20 healthy customers: 10 owe 100, 5 have 50 in advance, 5 are square. @return list<list<string>> */
function coTwenty(): array
{
    $rows = [];
    for ($i = 1; $i <= 20; $i++) {
        $rows[] = [(string) $i, "Cust {$i}", sprintf('0171200%04d', $i), "user{$i}", 'Home 5', 'Active', $i <= 10 ? '100' : ($i <= 15 ? '-50' : '0')];
    }

    return $rows;
}

function coSmsReady(): void
{
    DB::connection('tenant')->table('sms_gateway')->insert([
        'id' => 1, 'config_encrypted' => app(TenantCipher::class)->encrypt(json_encode(['url' => 'https://sms.example.test/send', 'method' => 'post', 'format' => 'form', 'number_format' => 'international', 'params' => "to={to}\nmsg={message}", 'success_text' => ''])),
        'last_test_ok' => true, 'updated_at' => now(),
    ]);
}

beforeEach(function () {
    config(['cache.default' => 'database']);
    app()->instance(ClockInterface::class, new MockClock('2026-12-09 04:00:00 UTC'));
    $this->t = app(TenantRegistrar::class)->register('CO', 'co-a', new ProvisioningInput('Boss', 'boss@co-a.test', Hash::make('correct-horse-battery')))->refresh();
    $this->owner = coIn($this->t, fn () => (int) TenantUser::query()->where('email', 'boss@co-a.test')->value('id'));
    coIn($this->t, fn () => app(Packages::class)->create($this->owner, 'HOME5', 'Home 5', 'pppoe', 5_000, 5_000, 40_000));
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('compares the old software with what we hold and lists who our rules would treat differently', function () {
    coIn($this->t, function () {
        coImport($this->owner, [
            ['1', 'Karim', '01712340001', 'k1', 'Home 5', 'Active', '100'],
            ['2', 'Rahim', '01712340002', 'r1', 'Home 5', 'Inactive', '-200'],   // switched off, owes nothing
            ['3', 'Salma', '01712340003', 's1', 'Home 5', 'Active', '1000'],      // active, owes 2.5 months
            ['4', 'Jamal', '01712340004', 'j1', 'Home 5', 'Left', '300'],         // gone, still owes
        ]);
        $r = app(MigrationParity::class)->report($this->owner);

        expect($r['counts_ok'])->toBeTrue()->and($r['checks']['customers'])->toBe(['source' => 4, 'ours' => 4, 'ok' => true])
            ->and($r['checks']['due_minor']['ours'])->toBe(140_000)->and($r['checks']['advance_minor']['ours'])->toBe(20_000)->and($r['balance_customers'])->toBe(4)
            ->and($r['lists'])->toBe(['disabled_without_dues' => 1, 'active_with_big_dues' => 1, 'left_with_dues' => 1])
            ->and($r['differ_percent'])->toBe(50.0)->and($r['billing_ok'])->toBeFalse();
        expect(app(MigrationParity::class)->rows($this->owner, 'active_with_big_dues'))->toHaveCount(1)
            ->and(app(MigrationParity::class)->rows($this->owner, 'active_with_big_dues')[0]['code'])->toStartWith('C');
        expect(fn () => app(MigrationParity::class)->rows($this->owner, 'nonsense'))->toThrow(MigrationException::class);
    });
});

it('does not let the ISP go live until the checks are green', function () {
    coIn($this->t, function () {
        app(StepUp::class)->grant($this->owner);
        coImport($this->owner, [['1', 'Karim', '01712340001', 'k1', 'Home 5', 'Inactive', '0'], ['2', 'Rahim', '01712340002', 'r1', 'Home 5', 'Inactive', '0']]); // all differ
        $c = app(FinancialCutover::class);
        $ready = $c->readiness($this->owner);
        $by = collect($ready['items'])->keyBy('key');
        expect($ready['can_run'])->toBeFalse()->and($by['billing_parity']['ok'])->toBeFalse()->and($by['sms_tested']['ok'])->toBeFalse()->and($by['data_imported']['ok'])->toBeTrue();
        expect(fn () => $c->execute($this->owner, '2026-12-09', 7, 0))->toThrow(MigrationException::class);
        expect(DB::connection('tenant')->table('invoices')->where('type', 'opening')->count())->toBe(0);
    });
});

it('turns the old dues and advances into ledger money in one step, and goes live', function () {
    coIn($this->t, function () {
        coImport($this->owner, coTwenty());
        coSmsReady();
        $c = app(FinancialCutover::class);

        // the password has to be asked for again
        expect(fn () => $c->execute($this->owner, '2026-12-09', 7, 15))->toThrow(AccessDenied::class);
        app(StepUp::class)->grant($this->owner);
        expect($c->readiness($this->owner)['can_run'])->toBeTrue();

        expect(fn () => $c->execute($this->owner, '2026-12-09', 7, 14))->toThrow(MigrationException::class); // wrong count
        expect(fn () => $c->execute($this->owner, '2026-13-45', 7, 15))->toThrow(MigrationException::class);
        expect(fn () => $c->execute($this->owner, '2027-02-01', 7, 15))->toThrow(MigrationException::class);   // future
        expect(DB::connection('tenant')->table('migration_cutover')->count())->toBe(0);

        $tot = $c->execute($this->owner, '2026-12-09', 7, 15);
        expect($tot)->toBe(['due_customers' => 10, 'due_minor' => 100_000, 'advance_customers' => 5, 'advance_minor' => 25_000]);

        $db = DB::connection('tenant');
        $wallets = app(Wallets::class);
        $debtor = (int) $db->table('customers')->where('name', 'Cust 1')->value('id');
        $saver = (int) $db->table('customers')->where('name', 'Cust 11')->value('id');
        expect($wallets->receivable($debtor))->toBe(10_000)->and($wallets->balance($saver))->toBe(5_000)->and($wallets->receivable($saver))->toBe(0);
        $inv = $db->table('invoices')->where('customer_id', $debtor)->first();
        expect($inv->type)->toBe('opening')->and((int) $inv->total_minor)->toBe(10_000)->and($inv->due_date)->toBe('2026-12-16')->and($inv->status)->toBe('issued');
        expect($db->table('invoices')->where('type', 'opening')->count())->toBe(10);
        expect($db->table('sms_messages')->count())->toBe(0); // nobody is texted about their old balance

        expect(app(TenantContext::class)->current()->operatingMode)->toBe('live')
            ->and(Tenant::query()->find($this->t->id)->operating_mode)->toBe('live');
        expect(fn () => $c->execute($this->owner, '2026-12-09', 7, 15))->toThrow(MigrationException::class); // only once
    });
});

it('takes the opening balances back by reversal and returns to shadow', function () {
    coIn($this->t, function () {
        coImport($this->owner, coTwenty());
        coSmsReady();
        app(StepUp::class)->grant($this->owner);
        $c = app(FinancialCutover::class);
        $c->execute($this->owner, '2026-12-09', 7, 15);

        expect(fn () => $c->rollback($this->owner, '   '))->toThrow(MigrationException::class);
        expect($c->rollback($this->owner, 'Parity was wrong'))->toBe(15);

        $db = DB::connection('tenant');
        $wallets = app(Wallets::class);
        $debtor = (int) $db->table('customers')->where('name', 'Cust 1')->value('id');
        $saver = (int) $db->table('customers')->where('name', 'Cust 11')->value('id');
        expect($wallets->receivable($debtor))->toBe(0)->and($wallets->balance($saver))->toBe(0);
        expect($db->table('invoices')->where('type', 'opening')->where('status', 'void')->count())->toBe(10)
            ->and($db->table('journals')->where('type', 'reversal')->count())->toBe(15) // nothing was deleted, everything was reversed
            ->and($db->table('migration_cutover')->value('status'))->toBe('rolled_back');
        expect(app(TenantContext::class)->current()->operatingMode)->toBe('shadow');
        expect(fn () => $c->rollback($this->owner, 'again'))->toThrow(MigrationException::class);
    });
});

it('refuses to undo once a customer has paid against the opening balance', function () {
    coIn($this->t, function () {
        coImport($this->owner, coTwenty());
        coSmsReady();
        app(StepUp::class)->grant($this->owner);
        $c = app(FinancialCutover::class);
        $c->execute($this->owner, '2026-12-09', 7, 15);
        DB::connection('tenant')->table('invoices')->where('type', 'opening')->orderBy('id')->limit(1)->update(['paid_minor' => 4_000, 'status' => 'partial']);

        expect(fn () => $c->rollback($this->owner, 'too late'))->toThrow(MigrationException::class, '1 customers');
        expect(DB::connection('tenant')->table('migration_cutover')->value('status'))->toBe('done');
    });
});

it('serves the mismatch list as a CSV, and only to someone who may run the migration', function () {
    coIn($this->t, function () {
        coImport($this->owner, [['1', '=HYPERLINK("x")', '01712340001', 'k1', 'Home 5', 'Inactive', '0']]);
        DB::connection('tenant')->table('users')->where('id', $this->owner)->update(['must_change_password' => false]);
    });
    $owner = coIn($this->t, fn () => TenantUser::query()->findOrFail($this->owner));
    $res = $this->actingAs($owner)->withSession([EnsureSessionIsValid::SESSION_TENANT => $this->t->uuid])->get('http://co-a.isp.test/admin/cutover/disabled_without_dues.csv');
    $res->assertOk();
    $body = $res->streamedContent();
    expect($body)->toContain('code,name,phone')->toContain("'=HYPERLINK");
});
