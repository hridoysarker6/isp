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
    $this->t = app(TenantRegistrar::class)->register('PS-Sub', 'ps-sub', new ProvisioningInput('Boss', 'boss@ps-sub.test', Hash::make('correct-horse-battery')))->refresh();
    $mk = fn (string $role) => PlatformUser::query()->create(['name' => ucfirst($role), 'email' => "{$role}@psub.test", 'role' => $role, 'password' => 'platform-pass-12345', 'status' => 'active']);
    $this->support = $mk('support');
    $this->billing = $mk('billing');
    $this->codes = ['psm-'.uniqid(), 'psy-'.uniqid()];
    $this->monthly = SaasPlan::query()->create(['code' => $this->codes[0], 'name' => 'M', 'price_minor' => 150000, 'billing_period' => 'monthly']);
    $this->sub = app(SubscriptionService::class)->start($this->t, $this->monthly);
    $this->c = fn (string $p = '') => 'http://admin.isp.test/'.ltrim($p, '/');
    $this->pay = fn (array $d = []) => $this->actingAs($this->billing, 'platform')->post(($this->c)("tenants/{$this->t->id}/paid"), $d);
    $this->rows = fn () => DB::connection('central')->table('saas_payments')->where('tenant_id', $this->t->id)->orderBy('id')->get();
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->table('platform_audit_logs')->delete();
    DB::connection('central')->table('saas_payments')->where('tenant_id', $this->t->id)->delete();
    SaasSubscription::query()->where('tenant_id', $this->t->id)->delete();
    SaasPlan::query()->whereIn('code', $this->codes)->delete();
    PlatformUser::query()->where('email', 'like', '%@psub.test')->delete();
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('adds whole periods to the time already paid for, and writes the payment down', function () {
    // trial runs to the 20th: paying on the 6th must not eat the trial days
    ($this->pay)(['method' => 'bkash', 'reference' => 'TX123'])->assertSessionHasNoErrors();
    $sub = $this->sub->refresh();
    expect($sub->status)->toBe('active')->and($sub->current_period_end->toDateString())->toBe('2027-01-20');

    ($this->pay)(['periods' => 2, 'amount_minor' => 250000])->assertSessionHasNoErrors();
    expect($this->sub->refresh()->current_period_end->toDateString())->toBe('2027-03-20');

    $rows = ($this->rows)();
    expect($rows)->toHaveCount(2)
        ->and((int) $rows[0]->amount_minor)->toBe(150000) // the plan price when no amount is typed
        ->and($rows[0]->reference)->toBe('TX123')
        ->and($rows[0]->period_start)->toBe('2026-12-20')
        ->and((int) $rows[1]->amount_minor)->toBe(250000)
        ->and((int) $rows[1]->recorded_by)->toBe($this->billing->id);

    $this->actingAs($this->support, 'platform')->get(($this->c)("tenants/{$this->t->id}"))->assertInertia(fn ($p) => $p->has('payments', 2)->where('subscription.price_minor', 150000));
});

it('starts a lapsed ISP from today, switches it back on, and adds a year on a yearly plan', function () {
    $yearly = SaasPlan::query()->create(['code' => $this->codes[1], 'name' => 'Y', 'price_minor' => 1500000, 'billing_period' => 'yearly']);
    $this->sub->forceFill(['status' => 'readonly', 'current_period_end' => '2026-11-01', 'plan_id' => $yearly->id])->save();
    Tenant::query()->whereKey($this->t->id)->update(['status' => 'readonly']);

    ($this->pay)()->assertSessionHasNoErrors();

    $sub = $this->sub->refresh();
    expect($sub->status)->toBe('active')->and($sub->current_period_end->toDateString())->toBe('2027-12-06')
        ->and(Tenant::query()->findOrFail($this->t->id)->status)->toBe('active')
        ->and((int) ($this->rows)()[0]->amount_minor)->toBe(1500000);
});

it('refuses a bad payment, and lets only billing staff record one', function () {
    ($this->pay)(['method' => 'barter'])->assertSessionHasErrors('method');
    ($this->pay)(['periods' => 0])->assertSessionHasErrors('periods');
    ($this->pay)(['amount_minor' => -5])->assertSessionHasErrors('amount_minor');
    $this->actingAs($this->support, 'platform')->post(($this->c)("tenants/{$this->t->id}/paid"), [])->assertForbidden();
    $this->actingAs($this->support, 'platform')->post(($this->c)("tenants/{$this->t->id}/extend"), ['days' => 7])->assertForbidden();
    expect(($this->rows)())->toHaveCount(0);
});

it('gives extra days without a payment, keeping a never-paid ISP on trial and a paying one active', function () {
    $extend = fn (int $days) => $this->actingAs($this->billing, 'platform')->post(($this->c)("tenants/{$this->t->id}/extend"), ['days' => $days])->assertSessionHasNoErrors();

    $extend(7);
    expect($this->sub->refresh()->status)->toBe('trialing')->and($this->sub->current_period_end->toDateString())->toBe('2026-12-27')->and(($this->rows)())->toHaveCount(0);

    ($this->pay)()->assertSessionHasNoErrors();
    app(SubscriptionService::class)->cancel($this->sub->refresh());
    $extend(10);
    $sub = $this->sub->refresh();
    expect($sub->status)->toBe('active')->and($sub->canceled_at)->toBeNull()->and($sub->current_period_end->toDateString())->toBe('2026-12-16')
        ->and(Tenant::query()->findOrFail($this->t->id)->status)->toBe('active');
});

it('lists every subscription with the days left, filtered by status, with the money received this month', function () {
    $page = fn (string $q = '') => $this->actingAs($this->support, 'platform')->get(($this->c)('subscriptions'.$q))->assertOk()->viewData('page')['props'];
    $mine = fn (array $props) => collect($props['rows'])->firstWhere('id', $this->t->id);

    expect($mine($page())['days_left'])->toBe(14)->and($mine($page('?status=trialing')))->not->toBeNull()->and($mine($page('?status=active')))->toBeNull();

    $before = $page()['received']['month_minor'];
    ($this->pay)()->assertSessionHasNoErrors();
    $after = $page('?status=active');
    expect($mine($after))->not->toBeNull()->and($after['received']['month_minor'] - $before)->toBe(150000)
        ->and(collect($after['received']['recent'])->pluck('tenant_id')->all())->toContain($this->t->id);
});
