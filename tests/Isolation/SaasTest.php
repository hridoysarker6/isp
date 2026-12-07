<?php

declare(strict_types=1);

use App\Domain\Auth\Http\EnsureSessionIsValid;
use App\Domain\Auth\TenantUser;
use App\Domain\OperatingMode\OperatingModeService;
use App\Domain\OperatingMode\SideEffectGuard;
use App\Domain\Permissions\StepUp;
use App\Domain\Saas\SaasPlan;
use App\Domain\Saas\SaasSubscription;
use App\Domain\Saas\SubscriptionService;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

beforeEach(function () {
    config(['cache.default' => 'database']);
    $this->clock = new MockClock('2026-12-06 08:00:00 UTC');
    app()->instance(ClockInterface::class, $this->clock);
    $this->t = app(TenantRegistrar::class)->register('SAAS-A', 'saas-a', new ProvisioningInput('Boss', 'boss@saas-a.test', Hash::make('correct-horse-battery')))->refresh();
    $this->owner = app(TenantContext::class)->run($this->t->toCurrent(), fn () => TenantUser::query()->firstOrFail());
    $this->session = [EnsureSessionIsValid::SESSION_TENANT => $this->t->uuid];
    $this->plan = SaasPlan::query()->create(['code' => 'starter-'.uniqid(), 'name' => 'Starter', 'price_minor' => 100000, 'limits' => ['staff' => 2]]);
    $this->subs = app(SubscriptionService::class);
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    SaasSubscription::query()->where('tenant_id', $this->t->id)->delete();
    $this->plan->delete();
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('walks trial, past due, read-only by the calendar and returns to active on payment', function () {
    $sub = $this->subs->start($this->t, $this->plan, trialDays: 14);
    expect($sub->status)->toBe('trialing')->and($this->t->refresh()->status)->toBe('trial');

    $this->clock->sleep(14 * 86400); // last trial day: still fine
    expect($this->subs->evaluate($sub))->toBe('trialing');

    $this->clock->sleep(86400);
    expect($this->subs->evaluate($sub))->toBe('past_due')->and($this->t->refresh()->status)->toBe('trial');

    $this->clock->sleep(6 * 86400);
    expect($this->subs->evaluate($sub))->toBe('past_due');
    $this->clock->sleep(86400);
    expect($this->subs->evaluate($sub))->toBe('readonly')->and($this->t->refresh()->status)->toBe('readonly');

    $this->subs->markPaid($sub, CarbonImmutable::parse('2027-01-31'));
    expect($sub->refresh()->status)->toBe('active')->and($this->t->refresh()->status)->toBe('active');
});

it('blocks staff writes while read-only but keeps reading, login, step-up and money routes open', function () {
    $sub = $this->subs->start($this->t, $this->plan, trialDays: 0);
    $this->clock->sleep((1 + 8) * 86400);
    $this->subs->evaluate($sub);
    $this->subs->evaluate($sub);
    expect($this->t->refresh()->status)->toBe('readonly');

    // signing in still works, or the ISP could not even see its own data or pay
    $this->post('http://saas-a.isp.test/login', ['email' => 'boss@saas-a.test', 'password' => 'correct-horse-battery'])
        ->assertSessionHasNoErrors()->assertRedirect('http://saas-a.isp.test/dashboard');

    $as = fn () => $this->actingAs($this->owner)->withSession($this->session);
    $as()->get('http://saas-a.isp.test/admin/users')->assertOk();

    app(TenantContext::class)->run($this->t->toCurrent(), fn () => app(StepUp::class)->grant($this->owner->id));
    $as()->post('http://saas-a.isp.test/admin/users', ['name' => 'X', 'email' => 'x@saas-a.test', 'role' => 'support', 'password' => 'temporary-pass-123'])
        ->assertSessionHasErrors('readonly');
    $as()->postJson('http://saas-a.isp.test/api/v1/me')->assertStatus(405); // route absent, not a read-only answer

    $as()->post('http://saas-a.isp.test/step-up', ['current_password' => 'correct-horse-battery'])->assertSessionHasNoErrors();
    $as()->post('http://saas-a.isp.test/logout')->assertRedirect();
});

it('keeps the line-of-money routes open in read-only', function () {
    $sub = $this->subs->start($this->t, $this->plan, trialDays: 0);
    $this->clock->sleep(9 * 86400);
    $this->subs->evaluateAll();
    $this->subs->evaluate($sub->refresh());
    $this->t->refresh();
    expect($this->t->status)->toBe('readonly');

    Route::middleware(['web', 'tenant', 'readonly.guard', 'auth'])->post('/_probe/pay', fn () => response('paid'))->name('money.receive');
    Route::middleware(['web', 'tenant', 'readonly.guard', 'auth'])->post('/_probe/edit', fn () => response('edited'))->name('customers.update');

    $as = fn () => $this->actingAs($this->owner)->withSession($this->session);
    $as()->post('http://saas-a.isp.test/_probe/pay')->assertOk()->assertSee('paid');
    $as()->post('http://saas-a.isp.test/_probe/edit')->assertSessionHasErrors('readonly');
});

it('enforces the plan staff limit', function () {
    $this->subs->start($this->t, $this->plan);
    app(TenantContext::class)->run($this->t->toCurrent(), fn () => app(StepUp::class)->grant($this->owner->id));
    $url = 'http://saas-a.isp.test/admin/users';
    $as = fn () => $this->actingAs($this->owner)->withSession($this->session);

    $as()->post($url, ['name' => 'B', 'email' => 'b@saas-a.test', 'role' => 'support', 'password' => 'temporary-pass-123'])->assertSessionHasNoErrors();
    $as()->post($url, ['name' => 'C', 'email' => 'c@saas-a.test', 'role' => 'support', 'password' => 'temporary-pass-123'])->assertSessionHasErrors('user');
    expect(app(TenantContext::class)->run($this->t->toCurrent(), fn () => DB::connection('tenant')->table('users')->count()))->toBe(2);
});

it('only logs outward actions in shadow mode and runs them once live, with an audited switch', function () {
    $ran = 0;
    $send = function () use (&$ran) {
        return app(SideEffectGuard::class)->run('sms', 'send', ['to' => '017xxxxxxxx'], function () use (&$ran) {
            $ran++;

            return 'sent';
        });
    };

    app(TenantContext::class)->run($this->t->toCurrent(), function () use ($send, &$ran) {
        expect($send())->toBeNull()->and($ran)->toBe(0)
            ->and(DB::connection('tenant')->table('shadow_command_log')->where('channel', 'sms')->count())->toBe(1);

        app(StepUp::class)->grant($this->owner->id);
        app(OperatingModeService::class)->set($this->owner->id, 'live');
        expect($send())->toBe('sent')->and($ran)->toBe(1)
            ->and(DB::connection('tenant')->table('shadow_command_log')->count())->toBe(1)
            ->and(DB::connection('tenant')->table('audit_logs')->where('action', 'operating_mode.changed')->count())->toBe(1);
    });
    expect(Tenant::query()->find($this->t->id)->operating_mode)->toBe('live');
});

it('takes a daily usage snapshot per tenant and is safe to repeat', function () {
    $this->artisan('saas:snapshot')->assertSuccessful();
    $this->artisan('saas:snapshot')->assertSuccessful();
    $rows = DB::connection('central')->table('saas_usage_snapshots')->where('tenant_id', $this->t->id)->get();
    expect($rows)->toHaveCount(1)->and($rows[0]->staff_users)->toBe(1);
});
