<?php

declare(strict_types=1);

use App\Domain\Platform\PlatformUser;
use App\Domain\Saas\SaasPlan;
use App\Domain\Saas\SaasSubscription;
use App\Domain\Saas\SubscriptionService;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

beforeEach(function () {
    config(['cache.default' => 'database', 'tenancy.central_host' => 'admin.isp.test']);
    app()->instance(ClockInterface::class, new MockClock('2026-12-06 08:00:00 UTC'));
    $this->t = app(TenantRegistrar::class)->register('PS-Life', 'ps-life', new ProvisioningInput('Boss', 'boss@ps-life.test', Hash::make('correct-horse-battery')))->refresh();
    $mk = fn (string $role) => PlatformUser::query()->create(['name' => ucfirst($role), 'email' => "{$role}@plife.test", 'role' => $role, 'password' => 'platform-pass-12345', 'status' => 'active']);
    $this->owner = $mk('owner');
    $this->support = $mk('support');
    $this->billing = $mk('billing');
    $this->code = 'plf-'.uniqid();
    $this->plan = SaasPlan::query()->create(['code' => $this->code, 'name' => 'M', 'price_minor' => 150000, 'billing_period' => 'monthly']);
    $this->sub = app(SubscriptionService::class)->start($this->t, $this->plan);
    $this->c = fn (string $p = '') => 'http://admin.isp.test/'.ltrim($p, '/');
    $this->as = fn (PlatformUser $u) => $this->actingAs($u, 'platform');
    $this->status = fn () => Tenant::query()->findOrFail($this->t->id)->status;
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->table('platform_audit_logs')->delete();
    DB::connection('central')->table('saas_payments')->where('tenant_id', $this->t->id)->delete();
    SaasSubscription::query()->where('tenant_id', $this->t->id)->delete();
    SaasPlan::query()->where('code', $this->code)->delete();
    PlatformUser::query()->where('email', 'like', '%@plife.test')->delete();
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('closes the ISP\'s own address when suspended and opens it again', function () {
    $this->get('http://ps-life.isp.test/login')->assertOk();

    ($this->as)($this->owner)->post(($this->c)("tenants/{$this->t->id}/suspend"), ['reason' => 'Unpaid for 60 days'])->assertSessionHasNoErrors();
    expect(($this->status)())->toBe('suspended');
    $this->get('http://ps-life.isp.test/login')->assertForbidden();

    ($this->as)($this->owner)->post(($this->c)("tenants/{$this->t->id}/resume"))->assertSessionHasNoErrors();
    expect(($this->status)())->toBe('trial');
    // open again: answered (a page or a redirect), no longer refused
    expect($this->get('http://ps-life.isp.test/login')->status())->toBeIn([200, 302]);

    $actions = DB::connection('central')->table('platform_audit_logs')->where('tenant_id', $this->t->id)->pluck('action')->all();
    expect($actions)->toContain('tenant.suspended')->toContain('tenant.resumed');
});

it('needs the right to manage, and a reason', function () {
    foreach ([$this->support, $this->billing] as $who) {
        ($this->as)($who)->post(($this->c)("tenants/{$this->t->id}/suspend"), ['reason' => 'x'])->assertForbidden();
    }
    ($this->as)($this->owner)->post(($this->c)("tenants/{$this->t->id}/suspend"), ['reason' => ''])->assertSessionHasErrors('reason');
    expect(($this->status)())->toBe('trial');
    ($this->as)($this->support)->get(($this->c)("tenants/{$this->t->id}"))->assertInertia(fn ($p) => $p->where('can.manage', false));
    ($this->as)($this->owner)->get(($this->c)("tenants/{$this->t->id}"))->assertInertia(fn ($p) => $p->where('can.manage', true));
});

it('is not undone by a payment, an extension or the nightly sweep', function () {
    ($this->as)($this->owner)->post(($this->c)("tenants/{$this->t->id}/suspend"), ['reason' => 'Abuse'])->assertSessionHasNoErrors();

    ($this->as)($this->billing)->post(($this->c)("tenants/{$this->t->id}/paid"), [])->assertSessionHasNoErrors();
    ($this->as)($this->billing)->post(($this->c)("tenants/{$this->t->id}/extend"), ['days' => 5])->assertSessionHasNoErrors();
    ($this->as)($this->billing)->post(($this->c)("tenants/{$this->t->id}/cancel"))->assertSessionHasNoErrors();
    expect(($this->status)())->toBe('suspended');

    // resumed, it follows its subscription: the cancelled one means read-only
    ($this->as)($this->owner)->post(($this->c)("tenants/{$this->t->id}/resume"))->assertSessionHasNoErrors();
    expect(($this->status)())->toBe('readonly');
});

it('refuses suspending twice or resuming a running ISP', function () {
    ($this->as)($this->owner)->post(($this->c)("tenants/{$this->t->id}/resume"))->assertSessionHasErrors('lifecycle');
    ($this->as)($this->owner)->post(($this->c)("tenants/{$this->t->id}/suspend"), ['reason' => 'a'])->assertSessionHasNoErrors();
    ($this->as)($this->owner)->post(($this->c)("tenants/{$this->t->id}/suspend"), ['reason' => 'b'])->assertSessionHasErrors('lifecycle');
});

it('closes an account only from suspended and only with the name typed', function () {
    ($this->as)($this->owner)->post(($this->c)("tenants/{$this->t->id}/terminate"), ['reason' => 'Left us', 'confirm_slug' => 'ps-life'])->assertSessionHasErrors('lifecycle');
    expect(($this->status)())->toBe('trial');

    ($this->as)($this->owner)->post(($this->c)("tenants/{$this->t->id}/suspend"), ['reason' => 'Owner asked'])->assertSessionHasNoErrors();
    ($this->as)($this->owner)->post(($this->c)("tenants/{$this->t->id}/terminate"), ['reason' => 'Left us', 'confirm_slug' => 'wrong'])->assertSessionHasErrors('lifecycle');
    expect(($this->status)())->toBe('suspended');

    ($this->as)($this->owner)->post(($this->c)("tenants/{$this->t->id}/terminate"), ['reason' => 'Left us', 'confirm_slug' => 'ps-life'])->assertSessionHasNoErrors();
    $t = Tenant::query()->findOrFail($this->t->id);
    expect($t->status)->toBe('terminated')->and($t->terminated_reason)->toBe('Left us')->and($t->terminated_at)->not->toBeNull()
        ->and($this->sub->refresh()->status)->toBe('canceled');
    $this->get('http://ps-life.isp.test/login')->assertNotFound();
    ($this->as)($this->owner)->post(($this->c)("tenants/{$this->t->id}/resume"))->assertSessionHasErrors('lifecycle');
    // the data is still there for the retention period
    expect(DB::connection('central')->select('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?', [$this->t->db_name]))->toHaveCount(1);
});
