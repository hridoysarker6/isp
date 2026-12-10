<?php

declare(strict_types=1);

use App\Domain\Auth\Http\EnsureSessionIsValid;
use App\Domain\Auth\TenantUser;
use App\Domain\Auth\UserAdministration;
use App\Domain\Core\Customers;
use App\Domain\Permissions\AccessDenied;
use App\Domain\Permissions\PermissionException;
use App\Domain\Permissions\StepUp;
use App\Domain\Service\Tickets;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

function tdIn(Tenant $t, Closure $fn): mixed
{
    return app(TenantContext::class)->run($t->toCurrent(), $fn);
}

/** @return array{customer: int, zone: int} A customer standing in a zone. */
function tdCustomer(int $owner, string $phone, ?int $zone = null): array
{
    $db = DB::connection('tenant');
    if ($zone === null) {
        $branch = (int) $db->table('branches')->insertGetId(['code' => 'B'.random_int(1, 99999), 'name' => 'Main', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $zone = (int) $db->table('zones')->insertGetId(['branch_id' => $branch, 'code' => 'Z'.random_int(1, 99999), 'name' => 'Zone '.random_int(1, 99999), 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }
    $made = app(Customers::class)->create($owner, ['name' => 'Cust '.$phone, 'phone' => $phone]);
    $db->table('customers')->where('id', $made['id'])->update(['zone_id' => $zone]);

    return ['customer' => $made['id'], 'zone' => $zone];
}

function tdStaff(int $owner, string $email, string $role): int
{
    return app(UserAdministration::class)->create($owner, ucfirst($role), $email, $role, 'temporary-pass-123')['id'];
}

beforeEach(function () {
    config(['cache.default' => 'database']);
    $this->clock = new MockClock('2026-12-09 04:00:00 UTC'); // 10:00 in Dhaka
    app()->instance(ClockInterface::class, $this->clock);
    $this->t = app(TenantRegistrar::class)->register('TD', 'td-a', new ProvisioningInput('Boss', 'boss@td-a.test', Hash::make('correct-horse-battery')))->refresh();
    $this->owner = tdIn($this->t, fn () => (int) TenantUser::query()->where('email', 'boss@td-a.test')->value('id'));
    tdIn($this->t, fn () => app(StepUp::class)->grant($this->owner));
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('takes the zone from the customer and needs a live reason', function () {
    tdIn($this->t, function () {
        $x = tdCustomer($this->owner, '01711000001');
        $tickets = app(Tickets::class);
        $id = $tickets->create($this->owner, $x['customer'], 'Fiber cut near the pole', null, 'no_internet', 'high', null, 'staff', 'fiber_cut');
        $row = DB::connection('tenant')->table('tickets')->find($id);
        expect($row->reason_code)->toBe('fiber_cut')->and((int) $row->zone_id)->toBe($x['zone']);

        // an older caller that gives no reason falls back to a sensible one
        $paid = $tickets->create(null, $x['customer'], 'Customer says: payment made', null, 'billing', 'high', null, 'customer');
        expect(DB::connection('tenant')->table('tickets')->find($paid)->reason_code)->toBe('billing');

        expect(fn () => $tickets->create($this->owner, $x['customer'], 'x', null, 'general', 'normal', null, 'staff', 'no_such_reason'))->toThrow(PermissionException::class);
    });
});

it('lets the owner add and hide reasons, but never "other", and a hidden reason cannot be used', function () {
    tdIn($this->t, function () {
        $x = tdCustomer($this->owner, '01711000002');
        $tickets = app(Tickets::class);
        $tickets->addReason($this->owner, 'Pole fell');
        $new = collect($tickets->reasons())->firstWhere('name', 'Pole fell');
        expect($new)->not->toBeNull();

        $tickets->toggleReason($this->owner, $new['code']);
        expect(collect($tickets->reasons())->pluck('code')->all())->not->toContain($new['code']);
        expect(fn () => $tickets->create($this->owner, $x['customer'], 'x', null, 'general', 'normal', null, 'staff', $new['code']))->toThrow(PermissionException::class);
        expect(fn () => $tickets->toggleReason($this->owner, 'other'))->toThrow(PermissionException::class);
        expect(fn () => $tickets->addReason($this->owner, '   '))->toThrow(PermissionException::class);
    });
});

it('gives a ticket to a technician who sees and works only their own', function () {
    tdIn($this->t, function () {
        $x = tdCustomer($this->owner, '01711000003');
        $tickets = app(Tickets::class);
        $tech = tdStaff($this->owner, 'rafiq@td-a.test', 'technician');
        $other = tdStaff($this->owner, 'karim@td-a.test', 'technician');
        $mine = $tickets->create($this->owner, $x['customer'], 'ONU red light', null, 'no_internet', 'normal', null, 'staff', 'onu_router');
        $theirs = $tickets->create($this->owner, $x['customer'], 'Slow in the evening', null, 'slow', 'normal', null, 'staff', 'slow');
        $tickets->assign($this->owner, $mine, $tech);
        $tickets->assign($this->owner, $theirs, $other);

        expect($tickets->isDispatcher($this->owner))->toBeTrue()->and($tickets->isDispatcher($tech))->toBeFalse();
        expect(collect($tickets->list($tech))->pluck('id')->all())->toBe([$mine]);
        expect(collect($tickets->list($this->owner))->count())->toBe(2);

        // somebody else's ticket is closed to them
        expect(fn () => $tickets->show($tech, $theirs))->toThrow(PermissionException::class);
        expect(fn () => $tickets->comment($tech, $theirs, 'hello'))->toThrow(PermissionException::class);
        expect(fn () => $tickets->close($tech, $theirs))->toThrow(PermissionException::class);
        expect(fn () => $tickets->start($tech, $theirs))->toThrow(PermissionException::class);
        // and a technician cannot hand tickets out
        expect(fn () => $tickets->assign($tech, $mine, $other))->toThrow(AccessDenied::class);

        $tickets->start($tech, $mine);
        expect(DB::connection('tenant')->table('tickets')->find($mine)->status)->toBe('working');
        $tickets->comment($tech, $mine, 'Replaced the patch cord');
        $tickets->close($tech, $mine);
        expect(DB::connection('tenant')->table('tickets')->find($mine)->status)->toBe('closed');
        // a closed ticket cannot be started again
        expect(fn () => $tickets->start($tech, $mine))->toThrow(PermissionException::class);
    });
});

it('refuses to hand a ticket to someone switched off', function () {
    tdIn($this->t, function () {
        $x = tdCustomer($this->owner, '01711000004');
        $tickets = app(Tickets::class);
        $tech = tdStaff($this->owner, 'off@td-a.test', 'technician');
        app(UserAdministration::class)->setStatus($this->owner, $tech, false);
        $id = $tickets->create($this->owner, $x['customer'], 'x', null, 'general', 'normal', null, 'staff', 'other');
        expect(fn () => $tickets->assign($this->owner, $id, $tech))->toThrow(PermissionException::class);
    });
});

it('shows each technician areas and load, with a red flag when overloaded', function () {
    tdIn($this->t, function () {
        $x = tdCustomer($this->owner, '01711000005');
        $tickets = app(Tickets::class);
        $tech = tdStaff($this->owner, 'busy@td-a.test', 'technician');
        $free = tdStaff($this->owner, 'free@td-a.test', 'technician');
        $tickets->setTechnicianZones($this->owner, $tech, [$x['zone']]);

        for ($i = 0; $i < Tickets::LOAD_WARN; $i++) {
            $id = $tickets->create($this->owner, $x['customer'], "Job {$i}", null, 'general', 'normal', null, 'staff', 'other');
            $tickets->assign($this->owner, $id, $tech);
        }
        $done = $tickets->create($this->owner, $x['customer'], 'Finished job', null, 'general', 'normal', null, 'staff', 'other');
        $tickets->assign($this->owner, $done, $free);
        $tickets->close($free, $done);

        $by = collect($tickets->technicians($this->owner))->keyBy('id');
        expect($by[$tech]['open'])->toBe(Tickets::LOAD_WARN)->and($by[$tech]['overloaded'])->toBeTrue()->and($by[$tech]['zone_ids'])->toBe([$x['zone']]);
        expect($by[$free]['open'])->toBe(0)->and($by[$free]['overloaded'])->toBeFalse()->and($by[$free]['done_today'])->toBe(1);

        // the zone filter keeps only that zone
        expect($tickets->list($this->owner, 'open', 100, $x['zone']))->toHaveCount(Tickets::LOAD_WARN);
        expect($tickets->list($this->owner, 'open', 100, $x['zone'] + 999))->toHaveCount(0);

        $tickets->setTechnicianZones($this->owner, $tech, []);
        expect(collect($tickets->technicians($this->owner))->keyBy('id')[$tech]['zones'])->toBe([]);
    });
});

it('sets areas only for a technician and only for real zones', function () {
    tdIn($this->t, function () {
        $x = tdCustomer($this->owner, '01711000006');
        $tickets = app(Tickets::class);
        $support = tdStaff($this->owner, 'desk@td-a.test', 'support');
        $tech = tdStaff($this->owner, 'tech@td-a.test', 'technician');
        expect(fn () => $tickets->setTechnicianZones($this->owner, $support, [$x['zone']]))->toThrow(PermissionException::class);
        expect(fn () => $tickets->setTechnicianZones($this->owner, $tech, [$x['zone'] + 999]))->toThrow(PermissionException::class);
        expect(fn () => $tickets->setTechnicianZones($tech, $tech, [$x['zone']]))->toThrow(AccessDenied::class);
    });
});

it('sends a technician to the field page after login', function () {
    $tech = tdIn($this->t, fn () => tdStaff($this->owner, 'field@td-a.test', 'technician'));
    tdIn($this->t, fn () => DB::connection('tenant')->table('users')->where('id', $tech)->update(['must_change_password' => false]));
    $user = tdIn($this->t, fn () => TenantUser::query()->findOrFail($tech));
    $session = [EnsureSessionIsValid::SESSION_TENANT => $this->t->uuid];

    $this->actingAs($user)->withSession($session)->get('http://td-a.isp.test/dashboard')->assertRedirect(route('technician.home', [], false));
    $this->actingAs($user)->withSession($session)->get('http://td-a.isp.test/technician')->assertOk();
});

it('keeps the normal dashboard for the owner', function () {
    tdIn($this->t, fn () => DB::connection('tenant')->table('users')->where('id', $this->owner)->update(['must_change_password' => false]));
    $owner = tdIn($this->t, fn () => TenantUser::query()->findOrFail($this->owner));

    $this->actingAs($owner)->withSession([EnsureSessionIsValid::SESSION_TENANT => $this->t->uuid])->get('http://td-a.isp.test/dashboard')->assertOk();
});
