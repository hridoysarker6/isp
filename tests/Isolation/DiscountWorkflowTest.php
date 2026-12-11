<?php

declare(strict_types=1);

use App\Domain\Auth\Http\EnsureSessionIsValid;
use App\Domain\Auth\TenantUser;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

function dwIn(Tenant $t, Closure $fn): mixed
{
    return app(TenantContext::class)->run($t->toCurrent(), $fn);
}

function dwStaff(Tenant $t, string $role, string $email): TenantUser
{
    return dwIn($t, function () use ($role, $email) {
        $db = DB::connection('tenant');
        $id = $db->table('users')->insertGetId(['name' => ucfirst($role), 'email' => $email, 'password' => Hash::make('x-long-password-1')]);
        $roleId = $db->table('roles')->where('code', $role)->value('id');
        $db->table('user_roles')->insert(['user_id' => $id, 'role_id' => $roleId]);
        $db->table('user_scopes')->insert(['user_id' => $id, 'role_id' => $roleId, 'scope_type' => 'all', 'scope_id' => 0]);

        return TenantUser::query()->findOrFail($id);
    });
}

beforeEach(function () {
    config(['cache.default' => 'database']);
    app()->instance(ClockInterface::class, new MockClock('2026-12-10 08:00:00 UTC'));
    $this->t = app(TenantRegistrar::class)->register('DW', 'dw-a', new ProvisioningInput('Boss', 'boss@dw-a.test', Hash::make('correct-horse-battery')))->refresh();
    $this->owner = dwIn($this->t, fn () => TenantUser::query()->where('email', 'boss@dw-a.test')->firstOrFail());
    $this->manager = dwStaff($this->t, 'manager', 'manager@dw-a.test');
    $this->support = dwStaff($this->t, 'support', 'support@dw-a.test');
    $this->operator = dwStaff($this->t, 'operator', 'operator@dw-a.test');
    $this->session = [EnsureSessionIsValid::SESSION_TENANT => $this->t->uuid];
    $this->as = fn (TenantUser $u) => tap($this, fn () => $this->flushSession())->actingAs($u)->withSession($this->session);
    $this->url = fn (string $p) => 'http://dw-a.isp.test/'.$p;
    dwIn($this->t, function () {
        $db = DB::connection('tenant');
        $customer = $db->table('customers')->insertGetId(['uuid' => (string) str()->uuid(), 'code' => 'C000001', 'name' => 'Rahim', 'phone' => '01711111111', 'status' => 'active']);
        $package = $db->table('packages')->insertGetId(['code' => 'P1', 'name' => 'Home 5', 'speed_down_kbps' => 5000, 'speed_up_kbps' => 5000, 'price_minor' => 100000]); // ৳1000
        $db->table('connections')->insert(['uuid' => (string) str()->uuid(), 'customer_id' => $customer, 'package_id' => $package, 'pppoe_username' => 'rahim1', 'billing_type' => 'postpaid', 'billing_cycle' => 'calendar', 'status' => 'active']);
        foreach ([2, 3, 4] as $i) { // a customer can have one request waiting at a time, so the over-limit cases use their own customers
            $c = $db->table('customers')->insertGetId(['uuid' => (string) str()->uuid(), 'code' => 'C00000'.$i, 'name' => 'Karim '.$i, 'phone' => '0171111111'.$i, 'status' => 'active']);
            $db->table('connections')->insert(['uuid' => (string) str()->uuid(), 'customer_id' => $c, 'package_id' => $package, 'pppoe_username' => 'karim'.$i, 'billing_type' => 'postpaid', 'billing_cycle' => 'calendar', 'status' => 'active']);
        }
    });
    $this->give = fn (TenantUser $u, string $type, float|int $amount, array $extra = []) => ($this->as)($u)->post(($this->url)('admin/discounts'),
        $extra + ['customer_code' => 'C000001', 'type' => $type, 'amount' => $amount, 'valid_from' => '2026-12-10', 'reason' => 'Loyal customer']);
    $this->count = fn () => dwIn($this->t, fn () => DB::connection('tenant')->table('discounts')->count());
    $this->pending = fn () => dwIn($this->t, fn () => DB::connection('tenant')->table('approval_requests')->where('status', 'pending')->orderBy('created_at')->orderBy('id')->pluck('id')->all());
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('gives a discount within the limit at once and sends a bigger one for approval, whatever form it takes', function () {
    ($this->give)($this->manager, 'percent', 5)->assertSessionHasNoErrors(); // manager limit is 10%
    ($this->give)($this->manager, 'fixed', 80)->assertSessionHasNoErrors();   // ৳80 of ৳1000 = 8%
    expect(($this->count)())->toBe(2)->and(($this->pending)())->toBe([]);

    ($this->give)($this->manager, 'percent', 10.5, ['customer_code' => 'C000002'])->assertSessionHasNoErrors(); // 10.5% rounds up, so it is over 10%
    ($this->give)($this->manager, 'fixed', 150, ['customer_code' => 'C000003'])->assertSessionHasNoErrors();    // 15%
    ($this->give)($this->support, 'fixed', 1, ['customer_code' => 'C000004'])->assertSessionHasNoErrors();      // support's limit is 0: any amount waits
    expect(($this->count)())->toBe(2)->and(($this->pending)())->toHaveCount(3);
});

it('carries a request out in the approver\'s name, and only for someone whose limit covers it', function () {
    ($this->give)($this->support, 'percent', 20)->assertSessionHasNoErrors();
    [$id] = ($this->pending)();
    ($this->as)($this->owner)->get(($this->url)('admin/approvals'))->assertInertia(fn ($p) => $p->where('waiting.0.type', 'discount.grant')->where('waiting.0.reference', '20%')->where('waiting.0.customer', 'Rahim (C000001)'));

    ($this->as)($this->manager)->post(($this->url)("admin/approvals/{$id}/approve"), ['note' => 'ok'])->assertSessionHasErrors('user'); // 20% is above the manager's 10%
    ($this->as)($this->support)->post(($this->url)("admin/approvals/{$id}/approve"), ['note' => 'mine'])->assertSessionHasErrors('user');
    expect(($this->count)())->toBe(0);

    ($this->as)($this->owner)->post(($this->url)("admin/approvals/{$id}/approve"), ['note' => 'Long-time customer'])->assertSessionHasNoErrors();
    $row = dwIn($this->t, fn () => DB::connection('tenant')->table('discounts')->first());
    expect($row->type)->toBe('percent')->and((int) $row->value)->toBe(2000)->and((int) $row->approved_by)->toBe($this->owner->id)->and((bool) $row->is_active)->toBeTrue();
    expect(($this->pending)())->toBe([]);

    ($this->give)($this->support, 'percent', 5)->assertSessionHasNoErrors();
    [$small] = ($this->pending)();
    ($this->as)($this->manager)->post(($this->url)("admin/approvals/{$small}/approve"), ['note' => 'fine'])->assertSessionHasNoErrors(); // 5% is within 10%
    expect(($this->count)())->toBe(2);
});

it('refuses people who may not discount, bad input and unknown customers, and lets a discount be stopped', function () {
    ($this->give)($this->operator, 'percent', 1)->assertForbidden();
    ($this->as)($this->operator)->get(($this->url)('admin/discounts'))->assertForbidden();
    ($this->give)($this->owner, 'percent', 150)->assertSessionHasErrors('user');
    ($this->give)($this->owner, 'percent', 5, ['valid_to' => '2026-12-01'])->assertSessionHasErrors('user');
    ($this->give)($this->owner, 'percent', 5, ['customer_code' => 'NOPE'])->assertSessionHasErrors('user');
    expect(($this->count)())->toBe(0);

    ($this->give)($this->owner, 'percent', 5)->assertSessionHasNoErrors();
    ($this->as)($this->owner)->get(($this->url)('admin/discounts'))->assertInertia(fn ($p) => $p->component('admin/Discounts')->where('discounts.0.state', 'running')->where('discounts.0.value', 500));
    $id = dwIn($this->t, fn () => (int) DB::connection('tenant')->table('discounts')->value('id'));
    ($this->as)($this->owner)->post(($this->url)("admin/discounts/{$id}/stop"))->assertSessionHasNoErrors();
    ($this->as)($this->owner)->get(($this->url)('admin/discounts'))->assertInertia(fn ($p) => $p->where('discounts.0.state', 'stopped'));
});
