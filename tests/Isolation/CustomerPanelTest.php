<?php

declare(strict_types=1);

use App\Domain\Auth\TenantUser;
use App\Domain\Auth\UserAdministration;
use App\Domain\Core\Customers;
use App\Domain\Core\Packages;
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

function cpIn(Tenant $t, Closure $fn): mixed
{
    return app(TenantContext::class)->run($t->toCurrent(), $fn);
}

/** A customer with one active line that expires on the given day. @return array{customer: int, conn: int} */
function cpCustomer(int $owner, int $pkg, string $user, string $phone, string $expires, string $level = 'normal'): array
{
    $c = app(Customers::class);
    $made = $c->create($owner, ['name' => 'Cust '.$user, 'phone' => $phone]);
    $conn = $c->addConnection($owner, $made['id'], $pkg, $user);
    DB::connection('tenant')->table('connections')->where('id', $conn['id'])->update(['status' => 'active', 'expires_on' => $expires, 'service_level' => $level]);
    DB::connection('tenant')->table('customers')->where('id', $made['id'])->update(['status' => 'active']);

    return ['customer' => $made['id'], 'conn' => $conn['id']];
}

beforeEach(function () {
    config(['cache.default' => 'database']);
    app()->instance(ClockInterface::class, new MockClock('2026-12-09 04:00:00 UTC')); // 10:00, 9 Dec in Dhaka
    $this->t = app(TenantRegistrar::class)->register('CP', 'cp-a', new ProvisioningInput('Boss', 'boss@cp-a.test', Hash::make('correct-horse-battery')))->refresh();
    $this->owner = cpIn($this->t, fn () => (int) TenantUser::query()->where('email', 'boss@cp-a.test')->value('id'));
    cpIn($this->t, function () {
        app(StepUp::class)->grant($this->owner);
        $this->pkg = app(Packages::class)->create($this->owner, 'HOME5', 'Home 5', 'pppoe', 5_000, 5_000, 50_000);
    });
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('counts the cards and shows exactly those customers when a card is clicked', function () {
    cpIn($this->t, function () {
        $c = app(Customers::class);
        cpCustomer($this->owner, $this->pkg, 'late', '01711000011', '2026-12-05');            // expired
        cpCustomer($this->owner, $this->pkg, 'today', '01711000012', '2026-12-09');           // today
        cpCustomer($this->owner, $this->pkg, 'soon', '01711000013', '2026-12-11');            // within 3 (today..+3 = 2 customers)
        cpCustomer($this->owner, $this->pkg, 'week', '01711000014', '2026-12-15');            // within 7
        cpCustomer($this->owner, $this->pkg, 'far', '01711000015', '2027-01-20');             // none
        cpCustomer($this->owner, $this->pkg, 'held', '01711000016', '2027-01-20', 'restricted'); // suspended

        $s = $c->summary($this->owner);
        expect($s['total'])->toBe(6)->and($s['active'])->toBe(6)->and($s['expired'])->toBe(1)->and($s['expire_today'])->toBe(1)
            ->and($s['expire_3'])->toBe(2)->and($s['expire_7'])->toBe(3)->and($s['suspended'])->toBe(1)->and($s['new_month'])->toBe(6);

        foreach (['expired', 'expire_today', 'expire_3', 'expire_7', 'suspended', 'active'] as $card) {
            $rows = $c->search($this->owner, null, null, 100, null, null, null, $card)['data'];
            expect($rows)->toHaveCount($s[$card]);
        }
        expect(fn () => $c->search($this->owner, null, null, 25, null, null, null, 'nonsense'))->toThrow(PermissionException::class);
    });
});

it('narrows by area and package together with a card', function () {
    cpIn($this->t, function () {
        $c = app(Customers::class);
        $pkg2 = app(Packages::class)->create($this->owner, 'HOME10', 'Home 10', 'pppoe', 10_000, 10_000, 80_000);
        $a = cpCustomer($this->owner, $this->pkg, 'a1', '01711000021', '2026-12-10');
        $b = cpCustomer($this->owner, $pkg2, 'b1', '01711000022', '2026-12-10');
        $db = DB::connection('tenant');
        $branch = (int) $db->table('branches')->insertGetId(['code' => 'B1', 'name' => 'Main', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $zone = (int) $db->table('zones')->insertGetId(['branch_id' => $branch, 'code' => 'Z1', 'name' => 'North', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $db->table('customers')->where('id', $a['customer'])->update(['zone_id' => $zone]);

        expect($c->search($this->owner, null, null, 25, null, $zone)['data'])->toHaveCount(1);
        expect($c->search($this->owner, null, null, 25, null, null, $pkg2)['data'])->toHaveCount(1)
            ->and($c->search($this->owner, null, null, 25, null, null, $pkg2)['data'][0]['id'])->toBe($b['customer']);
        expect($c->search($this->owner, null, null, 25, null, $zone, $pkg2, 'expire_3')['data'])->toHaveCount(0);
    });
});

it('gives contact links only to someone who may see the number, and logs every look', function () {
    cpIn($this->t, function () {
        $x = cpCustomer($this->owner, $this->pkg, 'q1', '01711000031', '2026-12-20');
        $c = app(Customers::class);
        $links = $c->contactLinks($this->owner, $x['customer']);
        expect($links['whatsapp'])->toBe('https://wa.me/8801711000031')->and($links['tel'])->toBe('tel:+8801711000031');
        $log = DB::connection('tenant')->table('data_access_logs')->where('subject_id', $x['customer'])->first();
        expect($log->field)->toBe('phone')->and($log->user_id)->toBe($this->owner);

        $accountant = app(UserAdministration::class)->create($this->owner, 'Acc', 'acc@cp-a.test', 'accountant', 'temporary-pass-123')['id'];
        expect(fn () => $c->contactLinks($accountant, $x['customer']))->toThrow(AccessDenied::class);
    });
});

it('lets a technician scan only the customer on their own ticket', function () {
    cpIn($this->t, function () {
        $x = cpCustomer($this->owner, $this->pkg, 'q2', '01711000041', '2026-12-20');
        $tickets = app(Tickets::class);
        $tech = app(UserAdministration::class)->create($this->owner, 'Tech', 'tech@cp-a.test', 'technician', 'temporary-pass-123')['id'];
        app(StepUp::class)->grant($tech);
        $mine = $tickets->create($this->owner, $x['customer'], 'No light', null, 'no_internet', 'normal', null, 'staff', 'onu_router');
        $other = $tickets->create($this->owner, $x['customer'], 'Slow', null, 'slow', 'normal', null, 'staff', 'slow');
        $tickets->assign($this->owner, $mine, $tech);

        expect($tickets->contact($tech, $mine)['whatsapp'])->toBe('https://wa.me/8801711000041');
        expect(fn () => $tickets->contact($tech, $other))->toThrow(PermissionException::class);
        expect($tickets->contact($this->owner, $other)['tel'])->toBe('tel:+8801711000041');
    });
});

it('refuses a QR for a number that is not a mobile number', function () {
    cpIn($this->t, function () {
        $x = cpCustomer($this->owner, $this->pkg, 'q3', '01711000051', '2026-12-20');
        DB::connection('tenant')->table('customers')->where('id', $x['customer'])->update(['phone' => '12345']);
        expect(fn () => app(Customers::class)->contactLinks($this->owner, $x['customer']))->toThrow(PermissionException::class);
    });
});
