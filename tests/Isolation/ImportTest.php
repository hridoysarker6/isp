<?php

declare(strict_types=1);

use App\Domain\Auth\Http\EnsureSessionIsValid;
use App\Domain\Auth\TenantUser;
use App\Domain\Core\Customers;
use App\Domain\Core\Packages;
use App\Domain\Migration\ImportService;
use App\Domain\Migration\MigrationException;
use App\Domain\Migration\Normalizer;
use App\Domain\Permissions\AccessDenied;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

function imIn(Tenant $t, Closure $fn): mixed
{
    return app(TenantContext::class)->run($t->toCurrent(), $fn);
}

/** @param list<list<string>> $rows */
function imCsv(array $rows): string
{
    $path = tempnam(sys_get_temp_dir(), 'imp');
    $h = fopen($path, 'w');
    foreach ($rows as $r) {
        fputcsv($h, $r);
    }
    fclose($h);

    return $path;
}

beforeEach(function () {
    config(['cache.default' => 'database']);
    app()->instance(ClockInterface::class, new MockClock('2026-12-07 08:00:00 UTC'));
    $this->t = app(TenantRegistrar::class)->register('IM', 'im-a', new ProvisioningInput('Boss', 'boss@im-a.test', Hash::make('correct-horse-battery')))->refresh();
    $this->ownerId = imIn($this->t, fn () => (int) TenantUser::query()->where('email', 'boss@im-a.test')->value('id'));
    imIn($this->t, function () {
        app(Packages::class)->create($this->ownerId, 'HOME5', 'Home 5', 'pppoe', 5_000, 5_000, 40_000);
    });
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('reads dates, taka and Bangla digits the way a clerk meant them', function () {
    expect(Normalizer::date('০৭/১২/২০২৬'))->toBe('2026-12-07')->and(Normalizer::date('7-12-26'))->toBe('2026-12-07')
        ->and(Normalizer::date('2026-12-07'))->toBe('2026-12-07')->and(Normalizer::date('45998'))->toBe('2025-12-07')
        ->and(Normalizer::date('31/02/2026'))->toBeNull()->and(Normalizer::date('12/07/2026', 'mdy'))->toBe('2026-12-07');
    expect(Normalizer::minor('৳ 1,200.5'))->toBe(120_050)->and(Normalizer::minor('Tk 500'))->toBe(50_000)->and(Normalizer::minor('(300)'))->toBe(-30_000)
        ->and(Normalizer::minor(''))->toBe(0)->and(Normalizer::minor('1.2.3'))->toBeNull();
});

it('checks a file without creating anything, then imports it once and keeps dues out of the ledger', function () {
    $file = imCsv([
        ['ID', 'Customer Name', 'Mobile', 'Username', 'Package', 'Status', 'Due', 'Join Date'],
        ['1', 'Karim', '+8801712345678', 'karim01', 'Home 5', 'Active', '৳ 500', '01/11/2026'],
        ['2', 'Rahim', '01812345678', 'rahim01', 'Home 5', 'Inactive', '-200', '১০/১০/২০২৬'],
        ['3', 'Salma', '01912345678', 'karim01', 'Home 5', 'Active', '0', ''],      // duplicate username
        ['4', '', '123', 'x1', 'Unknown Plan', 'Weird', 'abc', ''],                  // many problems
    ]);
    imIn($this->t, function () use ($file) {
        $svc = app(ImportService::class);
        $id = $svc->upload($this->ownerId, $file, 'old-isp.csv');
        $sum = $svc->check($this->ownerId, $id);

        expect($sum['total'])->toBe(4)->and($sum['valid'])->toBe(2)->and($sum['errors'])->toBe(2)
            ->and($sum['due_minor'])->toBe(50_000)->and($sum['advance_minor'])->toBe(20_000)
            ->and($sum['error_kinds'])->toHaveKeys(['username_duplicate_of', 'name_missing', 'phone_invalid', 'package_unmapped', 'status_unmapped', 'balance_invalid']);
        expect(DB::connection('tenant')->table('customers')->count())->toBe(0);
        expect(fn () => $svc->commit($this->ownerId, $id))->toThrow(MigrationException::class); // errors block a full commit

        $csv = $svc->errorRows($this->ownerId, $id);
        expect($csv)->toHaveCount(3)->and($csv[0][1])->toBe('problems');

        expect($svc->commit($this->ownerId, $id, allowPartial: true))->toBe(['imported' => 2, 'skipped' => 0]);
        expect($svc->commit($this->ownerId, $id, allowPartial: true))->toBe(['imported' => 0, 'skipped' => 0]); // a second run adds nothing

        $db = DB::connection('tenant');
        expect($db->table('customers')->count())->toBe(2)->and($db->table('connections')->count())->toBe(2)
            ->and($db->table('connections')->where('pppoe_username', 'rahim01')->value('status'))->toBe('paused')
            ->and((int) $db->table('migration_balances')->sum('amount_minor'))->toBe(30_000)
            ->and($db->table('customers')->where('name', 'Karim')->value('joined_at'))->toBe('2026-11-01')
            ->and($db->table('customers')->where('name', 'Rahim')->value('joined_at'))->toBe('2026-10-10');
        expect($db->table('journals')->count())->toBe(0); // dues wait for the financial cut-off
        expect($db->table('audit_logs')->where('action', 'migration.committed')->count())->toBe(2);
    });
});

it('lets the user map an odd package name, then undoes the whole batch', function () {
    $file = imCsv([['Name', 'Phone', 'Username', 'Plan'], ['Karim', '01712345678', 'k1', '5 Meg'], ['Rahim', '01812345678', 'r1', '5 Meg']]);
    imIn($this->t, function () use ($file) {
        $svc = app(ImportService::class);
        $id = $svc->upload($this->ownerId, $file, 'a.csv');
        expect($svc->check($this->ownerId, $id)['unmapped_packages'])->toBe(['5 Meg' => 2]);

        $pkg = (int) DB::connection('tenant')->table('packages')->value('id');
        $svc->saveMapping($this->ownerId, $id, ['name' => 'Name', 'phone' => 'Phone', 'pppoe_username' => 'Username', 'package' => 'Plan'], ['5 Meg' => $pkg], [], 'dmy');
        expect($svc->check($this->ownerId, $id)['errors'])->toBe(0);
        $svc->commit($this->ownerId, $id);
        expect(DB::connection('tenant')->table('customers')->count())->toBe(2);

        expect($svc->undo($this->ownerId, $id))->toBe(2);
        $db = DB::connection('tenant');
        expect($db->table('customers')->count())->toBe(0)->and($db->table('connections')->count())->toBe(0)
            ->and($db->table('migration_batches')->where('id', $id)->value('status'))->toBe('undone');
        // after undo the same usernames are free again
        expect($svc->check($this->ownerId, $id)['errors'])->toBe(0);
    });
});

it('refuses undo once an imported customer has been touched, and refuses a non-UTF-8 file', function () {
    $file = imCsv([['Name', 'Phone', 'Username', 'Package'], ['Karim', '01712345678', 'k1', 'HOME5']]);
    imIn($this->t, function () use ($file) {
        $svc = app(ImportService::class);
        $id = $svc->upload($this->ownerId, $file, 'a.csv');
        $svc->check($this->ownerId, $id);
        $svc->commit($this->ownerId, $id);
        app(Customers::class)->setStatus($this->ownerId, (int) DB::connection('tenant')->table('customers')->value('id'), 'blocked', 'unpaid');
        expect(fn () => $svc->undo($this->ownerId, $id))->toThrow(MigrationException::class);

        $bad = tempnam(sys_get_temp_dir(), 'bad');
        file_put_contents($bad, "Name,Phone\n\xA6\xB7\xC3,01712345678\n");
        expect(fn () => $svc->upload($this->ownerId, $bad, 'bijoy.csv'))->toThrow(MigrationException::class);
    });
});

it('does not let staff without migration.run import, and serves the pages', function () {
    imIn($this->t, function () {
        $db = DB::connection('tenant');
        $uid = $db->table('users')->insertGetId(['name' => 'Op', 'email' => 'op@im.test', 'password' => Hash::make('x-long-password-1')]);
        $role = $db->table('roles')->where('code', 'operator')->value('id');
        $db->table('user_roles')->insert(['user_id' => $uid, 'role_id' => $role]);
        $db->table('user_scopes')->insert(['user_id' => $uid, 'role_id' => $role, 'scope_type' => 'all', 'scope_id' => 0]);
        expect(fn () => app(ImportService::class)->upload($uid, imCsv([['Name'], ['x']]), 'a.csv'))->toThrow(AccessDenied::class);
    });

    $owner = imIn($this->t, fn () => TenantUser::query()->findOrFail($this->ownerId));
    $this->actingAs($owner)->withSession([EnsureSessionIsValid::SESSION_TENANT => $this->t->uuid])->get('http://im-a.isp.test/admin/imports')
        ->assertInertia(fn ($p) => $p->component('admin/Imports'));
});

it('imports ten thousand rows in one go and a rerun is harmless', function () {
    $rows = [['Name', 'Phone', 'Username', 'Package', 'Due']];
    for ($i = 1; $i <= 10_000; $i++) {
        $rows[] = ['Customer '.$i, '01'.(3 + $i % 7).str_pad((string) $i, 8, '0', STR_PAD_LEFT), 'user'.$i, 'HOME5', (string) ($i % 3 * 100)];
    }
    $file = imCsv($rows);
    imIn($this->t, function () use ($file) {
        $svc = app(ImportService::class);
        $start = microtime(true);
        $id = $svc->upload($this->ownerId, $file, 'big.csv');
        expect($svc->check($this->ownerId, $id)['valid'])->toBe(10_000);
        expect($svc->commit($this->ownerId, $id)['imported'])->toBe(10_000);
        expect(microtime(true) - $start)->toBeLessThan(180.0);
        expect($svc->commit($this->ownerId, $id)['imported'])->toBe(0);
        expect(DB::connection('tenant')->table('customers')->distinct()->count('code'))->toBe(10_000);
    });
});

it('reads an Excel file the same way as a CSV', function () {
    $path = sys_get_temp_dir().'/imp-'.uniqid().'.xlsx';
    $w = new Writer;
    $w->openToFile($path);
    foreach ([['Name', 'Phone', 'Username', 'Package', 'Join Date'], ['কামাল', '০১৭১২৩৪৫৬৭৮', 'kamal1', 'HOME5', '07/12/2026']] as $r) {
        $w->addRow(Row::fromValues($r));
    }
    $w->close();
    imIn($this->t, function () use ($path) {
        $svc = app(ImportService::class);
        $id = $svc->upload($this->ownerId, $path, 'book.xlsx');
        expect($svc->check($this->ownerId, $id)['valid'])->toBe(1);
        $svc->commit($this->ownerId, $id);
        expect(DB::connection('tenant')->table('customers')->value('name'))->toBe('কামাল');
    });
});
