<?php

declare(strict_types=1);

use App\Domain\Auth\TenantUser;
use App\Domain\Auth\UserAdministration;
use App\Domain\Hotspot\Vouchers;
use App\Domain\Network\Drivers\FakeDriver;
use App\Domain\Network\NetworkCommands;
use App\Domain\Network\NetworkDriver;
use App\Domain\Network\Routers;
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

function vcIn(Tenant $t, Closure $fn): mixed
{
    return app(TenantContext::class)->run($t->toCurrent(), $fn);
}

function vcLedger(string $code): int
{
    $row = DB::connection('tenant')->table('journal_lines')->join('ledger_accounts', 'ledger_accounts.id', '=', 'journal_lines.account_id')->where('ledger_accounts.code', $code)
        ->selectRaw('COALESCE(SUM(debit_minor),0) as d, COALESCE(SUM(credit_minor),0) as c')->first();

    return (int) $row->d - (int) $row->c;
}

beforeEach(function () {
    config(['cache.default' => 'database']);
    app()->instance(ClockInterface::class, new MockClock('2026-12-09 04:00:00 UTC'));
    $this->fake = new FakeDriver;
    app()->instance(NetworkDriver::class, $this->fake);
    $this->t = app(TenantRegistrar::class)->register('VC', 'vc-a', new ProvisioningInput('Boss', 'boss@vc-a.test', Hash::make('correct-horse-battery')))->refresh();
    $this->owner = vcIn($this->t, fn () => (int) TenantUser::query()->where('email', 'boss@vc-a.test')->value('id'));
    vcIn($this->t, function () {
        app(StepUp::class)->grant($this->owner);
        $this->drawer = app(MoneyAccounts::class)->create($this->owner, 'DRW', 'Counter', 'cash_drawer');
        $this->rid = app(Routers::class)->create($this->owner, ['name' => 'hs-1', 'host' => '10.200.0.9', 'api_user' => 'isp-api', 'api_password' => 'pw']);
        $r = app(Routers::class);
        $r->setMode($this->owner, $this->rid, 'normal');
        $r->testConnection($this->owner, $this->rid);
        $r->setWriteOwner($this->owner, $this->rid, 'new');
    });
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->table('router_tunnels')->where('tenant_id', $this->t->id)->delete();
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('makes codes that do not reach the router until one is sold, and books the money on the sale', function () {
    vcIn($this->t, function () {
        $v = app(Vouchers::class);
        $db = DB::connection('tenant');
        $plan = $v->createPlan($this->owner, '1 day', 2000, 1440, 500, 'hs-profile');
        $batch = $v->createBatch($this->owner, $plan, $this->rid, 5);
        $codes = $v->batchCodes($this->owner, $batch);
        expect($codes)->toHaveCount(5)->and(array_unique($codes))->toHaveCount(5)->and(strlen($codes[0]))->toBe(8)
            ->and($db->table('network_commands')->count())->toBe(0); // nothing sent for unsold codes

        $sold = $v->sell($this->owner, $plan, $this->drawer);
        expect($sold)->toMatchArray(['code' => $codes[0], 'plan' => '1 day', 'price_minor' => 2000, 'uptime_minutes' => 1440, 'data_mb' => 500])
            ->and($db->table('network_commands')->count())->toBe(1)
            ->and(vcLedger('REVENUE_SUBSCRIPTION'))->toBe(-2000)->and(vcLedger('CASH_ON_HAND'))->toBe(2000)
            ->and($db->table('network_commands')->value('payload'))->toContain($codes[0]);

        app(NetworkCommands::class)->runDue();
        $ran = $this->fake->executed[0];
        expect($ran['command'])->toBe('create_hotspot_user')->and($ran['payload'])->toMatchArray(['username' => $codes[0], 'profile' => 'hs-profile', 'uptime_minutes' => 1440, 'data_mb' => 500]);

        $second = $v->sell($this->owner, $plan, $this->drawer);
        expect($second['code'])->toBe($codes[1])->and($v->batchCodes($this->owner, $batch))->toHaveCount(3);
        // selling cannot run past the stock
        $v->sell($this->owner, $plan, $this->drawer);
        $v->sell($this->owner, $plan, $this->drawer);
        $v->sell($this->owner, $plan, $this->drawer);
        expect(fn () => $v->sell($this->owner, $plan, $this->drawer))->toThrow(PermissionException::class);
        expect($v->plans($this->owner)[0])->toMatchArray(['unused' => 0, 'sold' => 5, 'revenue_minor' => 10000]);
    });
});

it('takes a sold voucher back: money reversed, hotspot user removed, and never twice', function () {
    vcIn($this->t, function () {
        $v = app(Vouchers::class);
        $db = DB::connection('tenant');
        $plan = $v->createPlan($this->owner, '1 hour', 500, 60, null);
        $v->createBatch($this->owner, $plan, $this->rid, 2);
        $v->sell($this->owner, $plan, $this->drawer);
        $id = (int) $db->table('vouchers')->where('status', 'sold')->value('id');

        $v->void($this->owner, $id, 'wrong plan');
        expect(vcLedger('CASH_ON_HAND'))->toBe(0)->and(vcLedger('REVENUE_SUBSCRIPTION'))->toBe(0)
            ->and($db->table('network_commands')->where('command', 'remove_hotspot_user')->count())->toBe(1)
            ->and(fn () => $v->void($this->owner, $id, 'again'))->toThrow(PermissionException::class);

        $unsold = (int) $db->table('vouchers')->where('status', 'unused')->value('id');
        $v->void($this->owner, $unsold, 'misprint');
        expect($db->table('network_commands')->where('command', 'remove_hotspot_user')->count())->toBe(1) // nothing on the router to remove
            ->and(fn () => $v->sell($this->owner, $plan, $this->drawer))->toThrow(PermissionException::class);
    });
});

it('checks input, keeps unsold codes from non-managers and enforces who may do what', function () {
    vcIn($this->t, function () {
        $v = app(Vouchers::class);
        $mk = fn (string $role) => (int) app(UserAdministration::class)->create($this->owner, ucfirst($role), $role.'@vc-a.test', $role, 'correct-horse-battery')['id'];
        $operator = $mk('operator');
        $support = $mk('support');
        $plan = $v->createPlan($this->owner, 'Day', 1000, 1440, null);
        $v->createBatch($this->owner, $plan, $this->rid, 3);

        expect(fn () => $v->createPlan($this->owner, 'Day', 1000, 1440, null))->toThrow(PermissionException::class)
            ->and(fn () => $v->createPlan($this->owner, 'Free', 0, 60, null))->toThrow(PermissionException::class)
            ->and(fn () => $v->createPlan($this->owner, 'Odd', 100, 60, null, 'bad"profile'))->toThrow(PermissionException::class)
            ->and(fn () => $v->createBatch($this->owner, $plan, $this->rid, 501))->toThrow(PermissionException::class)
            ->and(fn () => $v->createBatch($this->owner, $plan, 9999, 5))->toThrow(PermissionException::class);

        // the counter operator sells but cannot make codes, read unsold ones or cancel
        $sold = $v->sell($operator, $plan, $this->drawer);
        expect($sold['code'])->toHaveLength(8)
            ->and(fn () => $v->createPlan($operator, 'X', 100, 60, null))->toThrow(AccessDenied::class)
            ->and(fn () => $v->batchCodes($operator, 1))->toThrow(AccessDenied::class)
            ->and(fn () => $v->void($operator, 1, 'x'))->toThrow(AccessDenied::class);
        $rows = collect($v->list($operator));
        expect($rows->firstWhere('status', 'unused')['code'])->toBeNull()->and($rows->firstWhere('status', 'sold')['code'])->toBe($sold['code']);
        expect(collect($v->list($this->owner))->firstWhere('status', 'unused')['code'])->not->toBeNull();

        // support may look but not sell
        expect($v->plans($support))->toHaveCount(1)->and(fn () => $v->sell($support, $plan, $this->drawer))->toThrow(AccessDenied::class);
    });
});
