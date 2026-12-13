<?php

declare(strict_types=1);

use App\Domain\Auth\Http\EnsureSessionIsValid;
use App\Domain\Auth\TenantUser;
use App\Domain\Core\Customers;
use App\Domain\Core\NumberSequences;
use App\Domain\Core\OrgStructure;
use App\Domain\Core\Packages;
use App\Domain\Core\PhoneNumber;
use App\Domain\Permissions\AccessDenied;
use App\Domain\Permissions\PermissionException;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

function icTenant(string $slug): Tenant
{
    return app(TenantRegistrar::class)->register(strtoupper($slug), $slug, new ProvisioningInput('Boss', "boss@{$slug}.test", Hash::make('correct-horse-battery')))->refresh();
}

function icIn(Tenant $t, Closure $fn): mixed
{
    return app(TenantContext::class)->run($t->toCurrent(), $fn);
}

/** A staff member with one role limited to one branch. */
function icStaff(string $role, ?int $branchId): int
{
    $db = DB::connection('tenant');
    $id = $db->table('users')->insertGetId(['name' => ucfirst($role), 'email' => $role.rand(100, 999).'@ic.test', 'password' => Hash::make('x-long-password-1')]);
    $roleId = $db->table('roles')->where('code', $role)->value('id');
    $db->table('user_roles')->insert(['user_id' => $id, 'role_id' => $roleId]);
    $db->table('user_scopes')->insert(['user_id' => $id, 'role_id' => $roleId, 'scope_type' => $branchId === null ? 'all' : 'branch', 'scope_id' => $branchId ?? 0]);

    return $id;
}

beforeEach(function () {
    config(['cache.default' => 'database']);
    app()->instance(ClockInterface::class, new MockClock('2026-12-07 08:00:00 UTC'));
    $this->t = icTenant('ic-a');
    $this->ownerId = icIn($this->t, fn () => (int) TenantUser::query()->where('email', 'boss@ic-a.test')->value('id'));
    $this->owner = icIn($this->t, fn () => TenantUser::query()->findOrFail($this->ownerId));
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('normalises Bangladeshi phone numbers however they are typed', function () {
    expect(PhoneNumber::normalize('+8801712345678'))->toBe('01712345678')
        ->and(PhoneNumber::normalize('০১৭১২-৩৪৫৬৭৮'))->toBe('01712345678')
        ->and(PhoneNumber::normalize('1712345678'))->toBe('01712345678')
        ->and(PhoneNumber::normalize('0212345678'))->toBeNull()
        ->and(PhoneNumber::normalize('abc'))->toBeNull();
});

it('hands out customer numbers without gaps or repeats, and restarts yearly sequences', function () {
    icIn($this->t, function () {
        $n = app(NumberSequences::class);
        expect($n->next('customer'))->toBe('C000001')->and($n->next('customer'))->toBe('C000002');
        expect($n->next('invoice'))->toBe('INV-2026-000001');
        app()->instance(ClockInterface::class, new MockClock('2027-01-02 08:00:00 UTC'));
        expect(app(NumberSequences::class)->next('invoice'))->toBe('INV-2027-000001')
            ->and(app(NumberSequences::class)->next('customer'))->toBe('C000003');
    });
});

it('builds branch, zone and POP and rejects staff without org.manage', function () {
    icIn($this->t, function () {
        $org = app(OrgStructure::class);
        $b = $org->createBranch($this->ownerId, 'DHK', 'Dhaka');
        $z = $org->createZone($this->ownerId, $b, 'DHK-N', 'Uttara');
        $org->createPop($this->ownerId, $z, 'Sector 7 POP');
        expect($org->tree($this->ownerId)[0]['zones'][0]['pops'][0]['name'])->toBe('Sector 7 POP');

        expect(fn () => $org->createBranch($this->ownerId, 'DHK', 'Again'))->toThrow(PermissionException::class);
        $op = icStaff('operator', null);
        expect(fn () => $org->createBranch($op, 'CTG', 'Chattogram'))->toThrow(AccessDenied::class);
    });
});

it('keeps price history so an old date still resolves to its old price', function () {
    icIn($this->t, function () {
        $p = app(Packages::class);
        $id = $p->create($this->ownerId, 'HOME10', 'Home 10 Mbps', 'pppoe', 10_000, 10_000, 50_000);
        $p->changePrice($this->ownerId, $id, 60_000, '2027-01-01');

        expect($p->priceOn($id, '2026-12-31'))->toBe(50_000)
            ->and($p->priceOn($id, '2027-01-01'))->toBe(60_000)
            ->and((int) DB::connection('tenant')->table('packages')->where('id', $id)->value('price_minor'))->toBe(50_000); // current stays until the date
        expect(fn () => $p->changePrice($this->ownerId, $id, 1, '2026-12-01'))->toThrow(PermissionException::class);
    });
});

it('creates a customer with a connection and refuses a duplicate PPPoE username', function () {
    icIn($this->t, function () {
        $pkg = app(Packages::class)->create($this->ownerId, 'HOME5', 'Home 5', 'pppoe', 5_000, 5_000, 40_000);
        $c = app(Customers::class);
        $made = $c->create($this->ownerId, ['name' => 'Karim', 'phone' => '০১৭১২৩৪৫৬৭৮', 'area' => 'Uttara']);
        expect($made['code'])->toBe('C000001');

        $conn = $c->addConnection($this->ownerId, $made['id'], $pkg, 'Karim01', 'secret-pass');
        $row = DB::connection('tenant')->table('connections')->find($conn['id']);
        expect($row->pppoe_username)->toBe('karim01')->and($row->billing_type)->toBe('prepaid_invoice')->and($row->status)->toBe('pending')
            ->and($row->pppoe_password_encrypted)->not->toBe('secret-pass')->and($row->pppoe_password_encrypted)->not->toBeNull();

        $other = $c->create($this->ownerId, ['name' => 'Rahim', 'phone' => '01812345678']);
        expect(fn () => $c->addConnection($this->ownerId, $other['id'], $pkg, 'KARIM01'))->toThrow(PermissionException::class)
            ->and(fn () => $c->addConnection($this->ownerId, $other['id'], $pkg))->toThrow(PermissionException::class); // pppoe needs a username
        expect(fn () => $c->create($this->ownerId, ['name' => 'X', 'phone' => '123']))->toThrow(PermissionException::class);
    });
});

it('finds customers by name, phone, code or PPPoE username and writes status history', function () {
    icIn($this->t, function () {
        $pkg = app(Packages::class)->create($this->ownerId, 'HOME5', 'Home 5', 'pppoe', 5_000, 5_000, 40_000);
        $c = app(Customers::class);
        $a = $c->create($this->ownerId, ['name' => 'Karim Uddin', 'phone' => '01712345678']);
        $c->addConnection($this->ownerId, $a['id'], $pkg, 'karim01');
        $c->create($this->ownerId, ['name' => 'Rahim', 'phone' => '01812345678']);

        $ids = fn (string $term) => array_column($c->search($this->ownerId, $term)['data'], 'code');
        expect($ids('karim'))->toBe(['C000001'])->and($ids('+8801712345678'))->toBe(['C000001'])
            ->and($ids('C000002'))->toBe(['C000002'])->and($ids('KARIM01'))->toBe(['C000001'])->and($ids('nobody'))->toBe([]);
        // the full number is in the list so staff can call from it; only the roles in ui.mask_phone_for_roles see it part-hidden
        $row = collect($c->search($this->ownerId)['data'])->firstWhere('code', 'C000001');
        expect($row['phone'])->toBe('01712345678')->and($row['phone_masked'])->toBeFalse()
            ->and($row['connection']['pppoe_username'])->toBe('karim01')->and($row['connection']['package'])->toBe('Home 5')->and($row['connections'])->toBe(1);
        app(\App\Domain\Settings\SettingsService::class)->set('ui.mask_phone_for_roles', \App\Domain\Settings\ScopeType::Tenant, 0, ['owner']);
        app(\App\Domain\Settings\SettingsResolver::class)->forget('ui.mask_phone_for_roles');
        expect($c->search($this->ownerId)['data'][0]['phone'])->not->toContain('1234567')->and($c->search($this->ownerId)['data'][0]['phone_masked'])->toBeTrue();

        $c->setStatus($this->ownerId, $a['id'], 'active', 'installed');
        expect($c->show($this->ownerId, $a['id'])['history'][0]['to_status'])->toBe('active');
    });
});

it('shows a branch-limited staff member only their own branch customers', function () {
    icIn($this->t, function () {
        $org = app(OrgStructure::class);
        $b1 = $org->createBranch($this->ownerId, 'B1', 'One');
        $b2 = $org->createBranch($this->ownerId, 'B2', 'Two');
        $z1 = $org->createZone($this->ownerId, $b1, 'Z1', 'Z One');
        $z2 = $org->createZone($this->ownerId, $b2, 'Z2', 'Z Two');
        $c = app(Customers::class);
        $mine = $c->create($this->ownerId, ['name' => 'Mine', 'phone' => '01711111111', 'branch_id' => $b1, 'zone_id' => $z1]);
        $c->create($this->ownerId, ['name' => 'Theirs', 'phone' => '01722222222', 'branch_id' => $b2, 'zone_id' => $z2]);

        $staff = icStaff('support', $b1);
        expect(array_column($c->search($staff)['data'], 'code'))->toBe([$mine['code']]);
        expect(fn () => $c->create($this->ownerId, ['name' => 'Bad', 'phone' => '01733333333', 'branch_id' => $b1, 'zone_id' => $z2]))->toThrow(PermissionException::class);
        $theirs = (int) DB::connection('tenant')->table('customers')->where('name', 'Theirs')->value('id');
        expect(fn () => $c->show($staff, $theirs))->toThrow(PermissionException::class);
    });
});

it('serves the customer, package and org pages and keeps one ISP out of another', function () {
    $session = [EnsureSessionIsValid::SESSION_TENANT => $this->t->uuid];
    $url = fn (string $p) => 'http://ic-a.isp.test/'.$p;
    icIn($this->t, function () {
        $pkg = app(Packages::class)->create($this->ownerId, 'HOME5', 'Home 5', 'pppoe', 5_000, 5_000, 40_000);
        app(Customers::class)->create($this->ownerId, ['name' => 'Karim', 'phone' => '01712345678']);
    });

    $this->actingAs($this->owner)->withSession($session)->get($url('customers'))
        ->assertInertia(fn ($p) => $p->component('customers/Index')->has('customers', 1)->has('packages', 1));
    $this->actingAs($this->owner)->withSession($session)->get($url('admin/packages'))
        ->assertInertia(fn ($p) => $p->component('admin/Packages')->has('packages', 1));
    $this->actingAs($this->owner)->withSession($session)->get($url('admin/org'))
        ->assertInertia(fn ($p) => $p->component('admin/Org'));

    $this->actingAs($this->owner)->withSession($session)->post($url('customers'), ['name' => 'Salma', 'phone' => '01955555555'])
        ->assertRedirect();

    $second = icTenant('ic-b');
    try {
        expect(icIn($second, fn () => DB::connection('tenant')->table('customers')->count()))->toBe(0);
    } finally {
        app(TenantContext::class)->switchTo(null);
        DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$second->db_name.'`');
        DB::connection('central')->statement("DROP USER IF EXISTS '{$second->db_user}'@'%'");
    }
});
