<?php

declare(strict_types=1);

use App\Domain\Auth\Http\EnsureSessionIsValid;
use App\Domain\Auth\TenantUser;
use App\Domain\Auth\UserAdministration;
use App\Domain\Inventory\Inventory;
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

function invIn(Tenant $t, Closure $fn): mixed
{
    return app(TenantContext::class)->run($t->toCurrent(), $fn);
}

function invCustomer(string $code): int
{
    return (int) DB::connection('tenant')->table('customers')->insertGetId(['uuid' => (string) str()->uuid(), 'code' => $code, 'name' => 'Cust '.$code, 'phone' => '01711111111', 'status' => 'active']);
}

beforeEach(function () {
    config(['cache.default' => 'database']);
    app()->instance(ClockInterface::class, new MockClock('2026-12-09 04:00:00 UTC'));
    $this->t = app(TenantRegistrar::class)->register('INV', 'inv-a', new ProvisioningInput('Boss', 'boss@inv-a.test', Hash::make('correct-horse-battery')))->refresh();
    $this->owner = invIn($this->t, fn () => (int) TenantUser::query()->where('email', 'boss@inv-a.test')->value('id'));
    invIn($this->t, fn () => app(StepUp::class)->grant($this->owner));
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('keeps count of plain stock through receive, issue, install, return and damage', function () {
    invIn($this->t, function () {
        $svc = app(Inventory::class);
        $cable = $svc->createItem($this->owner, 'cat6', 'Cat6 cable', 'cable', 'm', false, 100);
        $tech = app(UserAdministration::class)->create($this->owner, 'Tech', 'tech@inv-a.test', 'technician', 'temporary-pass-123')['id'];
        $c = invCustomer('C1');
        $qty = fn () => collect($svc->stock($this->owner)['items'])->firstWhere('id', $cable);

        $svc->receive($this->owner, $cable, 500, [], 1500, 'Dhaka Cables', null);
        expect($qty()['store'])->toBe(500)->and($qty()['low'])->toBeFalse();
        $svc->issue($this->owner, $cable, 200, [], $tech, null);
        expect($qty()['store'])->toBe(300)->and($qty()['carried'])->toBe(200);

        $svc->install($tech, $cable, 80, [], $c, null, null);   // technician fits from his own stock
        expect($qty()['carried'])->toBe(120)->and($qty()['store'])->toBe(300);
        $svc->giveBack($tech, $cable, 20, [], null, null);
        expect($qty()['carried'])->toBe(100)->and($qty()['store'])->toBe(320);
        $svc->damage($tech, $cable, 10, [], null, false, 'Rat bite');
        expect($qty()['carried'])->toBe(90)->and($qty()['store'])->toBe(320);

        $svc->install($this->owner, $cable, 250, [], $c, null, null); // manager fits straight from the store → low stock
        expect($qty()['store'])->toBe(70)->and($qty()['low'])->toBeTrue()
            ->and((int) DB::connection('tenant')->table('inventory_moves')->where('item_id', $cable)->sum('quantity'))->toBe(70);
    });
});

it('tracks serial units from the store to the customer and back', function () {
    invIn($this->t, function () {
        $svc = app(Inventory::class);
        $onu = $svc->createItem($this->owner, 'onu-x', 'GPON ONU', 'onu', 'pcs', true, 2);
        $tech = app(UserAdministration::class)->create($this->owner, 'Tech', 'tech@inv-a.test', 'technician', 'temporary-pass-123')['id'];
        $c = invCustomer('C2');
        $db = DB::connection('tenant');
        $status = fn (string $s) => $db->table('inventory_serials')->where('serial', $s)->value('status');

        $svc->receive($this->owner, $onu, 0, ['abc-001', 'ABC-002', 'abc-003'], 250000, null, null);
        expect($status('ABC-001'))->toBe('in_stock')
            ->and(fn () => $svc->receive($this->owner, $onu, 0, ['ABC-001'], null, null, null))->toThrow(PermissionException::class); // duplicate serial

        $svc->issue($this->owner, $onu, 0, ['ABC-001', 'ABC-002'], $tech, null);
        expect($status('ABC-001'))->toBe('with_staff')
            ->and(fn () => $svc->install($tech, $onu, 0, ['ABC-003'], $c, null, null))->toThrow(PermissionException::class); // not in his hands

        $svc->install($tech, $onu, 0, ['abc-001'], $c, null, 'new line');
        expect($status('ABC-001'))->toBe('installed')
            ->and((int) $db->table('inventory_serials')->where('serial', 'ABC-001')->value('customer_id'))->toBe($c)
            ->and(collect($svc->whereIsIt($this->owner)['units'])->firstWhere('serial', 'ABC-001')['customer'])->toBe('Cust C2');

        $svc->recover($tech, $onu, 'ABC-001', null, 'customer left');
        expect($status('ABC-001'))->toBe('with_staff');
        $svc->giveBack($tech, $onu, 0, ['ABC-001', 'ABC-002'], null, null);
        expect($status('ABC-001'))->toBe('in_stock')
            ->and(collect($svc->stock($this->owner)['items'])->firstWhere('id', $onu)['store'])->toBe(3);

        $svc->damage($this->owner, $onu, 0, ['ABC-003'], null, true, 'stolen');
        expect($status('ABC-003'))->toBe('lost')
            ->and(collect($svc->stock($this->owner)['items'])->firstWhere('id', $onu)['store'])->toBe(2);
    });
});

it('never lets stock go negative or move what is not there', function () {
    invIn($this->t, function () {
        $svc = app(Inventory::class);
        $tech = app(UserAdministration::class)->create($this->owner, 'Tech', 'tech@inv-a.test', 'technician', 'temporary-pass-123')['id'];
        $conn = $svc->createItem($this->owner, 'rj45', 'RJ45 connector', 'connector', 'pcs', false, 0);
        $svc->receive($this->owner, $conn, 10, [], null, null, null);

        expect(fn () => $svc->issue($this->owner, $conn, 11, [], $tech, null))->toThrow(PermissionException::class)
            ->and(fn () => $svc->issue($this->owner, $conn, 0, [], $tech, null))->toThrow(PermissionException::class)
            ->and(fn () => $svc->issue($this->owner, $conn, 1, [], 999999, null))->toThrow(PermissionException::class)
            ->and(fn () => $svc->giveBack($tech, $conn, 1, [], null, null))->toThrow(PermissionException::class) // carries nothing
            ->and(fn () => $svc->install($this->owner, $conn, 11, [], invCustomer('C3'), null, null))->toThrow(PermissionException::class)
            ->and(fn () => $svc->install($this->owner, $conn, 1, [], 999999, null, null))->toThrow(PermissionException::class)
            ->and(fn () => $svc->damage($this->owner, $conn, 1, [], null, false, '  '))->toThrow(PermissionException::class)
            ->and((int) DB::connection('tenant')->table('inventory_moves')->where('item_id', $conn)->sum('quantity'))->toBe(10);
    });
});

it('lets a technician use only his own stock and a stock-keeper do the rest', function () {
    invIn($this->t, function () {
        $svc = app(Inventory::class);
        $admin = app(UserAdministration::class);
        $tech = $admin->create($this->owner, 'Tech', 'tech@inv-a.test', 'technician', 'temporary-pass-123')['id'];
        $other = $admin->create($this->owner, 'Other', 'other@inv-a.test', 'technician', 'temporary-pass-123')['id'];
        $op = $admin->create($this->owner, 'Op', 'op@inv-a.test', 'operator', 'temporary-pass-123')['id'];
        $item = $svc->createItem($this->owner, 'tape', 'Tape', 'other', 'pcs', false, 0);
        $svc->receive($this->owner, $item, 20, [], null, null, null);
        $svc->issue($this->owner, $item, 5, [], $tech, null);
        $svc->issue($this->owner, $item, 3, [], $other, null);

        expect(fn () => $svc->receive($tech, $item, 5, [], null, null, null))->toThrow(PermissionException::class)
            ->and(fn () => $svc->issue($tech, $item, 1, [], $other, null))->toThrow(PermissionException::class)
            ->and(fn () => $svc->adjustTo($tech, $item, 99, 'x'))->toThrow(AccessDenied::class)
            ->and(fn () => $svc->giveBack($tech, $item, 1, [], $other, null))->toThrow(PermissionException::class)  // cannot act for someone else
            ->and(fn () => $svc->createItem($tech, 'zz', 'zz', 'other', 'pcs', false, 0))->toThrow(AccessDenied::class)
            ->and(fn () => $svc->stock($op))->toThrow(AccessDenied::class);

        $mine = $svc->stock($tech);
        expect($mine['mine_only'])->toBeTrue()->and($mine['items'])->toHaveCount(1)->and($mine['items'][0]['mine'])->toBe(5)->and($mine['items'][0]['store'])->toBeNull();
        $where = $svc->whereIsIt($tech);
        expect($where['holdings'])->toHaveCount(1)->and($where['holdings'][0]['staff'])->toBe('Tech')
            ->and(collect($svc->history($tech))->pluck('staff')->unique()->all())->toBe(['Tech']);
    });
});

it('corrects a stock count only with a reason and records the difference', function () {
    invIn($this->t, function () {
        $svc = app(Inventory::class);
        $item = $svc->createItem($this->owner, 'tie', 'Cable ties', 'other', 'pcs', false, 0);
        $svc->receive($this->owner, $item, 100, [], null, null, null);
        expect(fn () => $svc->adjustTo($this->owner, $item, 90, ''))->toThrow(PermissionException::class);
        $svc->adjustTo($this->owner, $item, 92, 'stock-take');
        $svc->adjustTo($this->owner, $item, 92, 'again'); // no change, no row

        expect(DB::connection('tenant')->table('inventory_moves')->where('item_id', $item)->where('kind', 'adjust')->pluck('quantity')->map(fn ($q) => (int) $q)->all())->toBe([-8])
            ->and(collect($svc->stock($this->owner)['items'])->firstWhere('id', $item)['store'])->toBe(92)
            ->and(DB::connection('tenant')->table('audit_logs')->where('action', 'inventory.adjusted')->count())->toBe(1);

        $onu = $svc->createItem($this->owner, 'o2', 'ONU', 'onu', 'pcs', true, 0);
        expect(fn () => $svc->adjustTo($this->owner, $onu, 5, 'x'))->toThrow(PermissionException::class)
            ->and(fn () => $svc->createItem($this->owner, 'tie', 'dup', 'other', 'pcs', false, 0))->toThrow(PermissionException::class)
            ->and(fn () => $svc->createItem($this->owner, 'bad code', 'x', 'other', 'pcs', false, 0))->toThrow(PermissionException::class)
            ->and(fn () => $svc->createItem($this->owner, 'm1', 'x', 'cable', 'm', true, 0))->toThrow(PermissionException::class);
    });
});

it('opens the inventory page with the active staff list', function () {
    $owner = invIn($this->t, fn () => TenantUser::query()->findOrFail($this->owner));

    $this->actingAs($owner)->withSession([EnsureSessionIsValid::SESSION_TENANT => $this->t->uuid])
        ->get('http://inv-a.isp.test/admin/inventory')->assertOk()
        ->assertInertia(fn ($p) => $p->component('admin/Inventory')->has('staff', 1));
});
