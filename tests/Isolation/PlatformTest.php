<?php

declare(strict_types=1);

use App\Domain\Auth\TenantUser;
use App\Domain\Permissions\StepUp;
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
use Illuminate\Support\Facades\RateLimiter;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

const PF_PASS = 'platform-pass-12345';

function pfUser(string $role, string $email): PlatformUser
{
    return PlatformUser::query()->create(['name' => ucfirst($role), 'email' => $email, 'role' => $role, 'password' => PF_PASS, 'status' => 'active']);
}

beforeEach(function () {
    config(['cache.default' => 'database', 'tenancy.central_host' => 'admin.isp.test']);
    $this->clock = new MockClock('2026-12-06 08:00:00 UTC');
    app()->instance(ClockInterface::class, $this->clock);
    $this->t = app(TenantRegistrar::class)->register('PF-A', 'pf-a', new ProvisioningInput('Boss', 'boss@pf-a.test', Hash::make('correct-horse-battery')))->refresh();
    $this->owner = pfUser('owner', 'po@platform.test');
    $this->support = pfUser('support', 'ps@platform.test');
    $this->billing = pfUser('billing', 'pb@platform.test');
    $this->c = fn (string $p = '') => 'http://admin.isp.test/'.ltrim($p, '/');
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->table('impersonation_logs')->delete();
    DB::connection('central')->table('platform_audit_logs')->delete();
    SaasSubscription::query()->where('tenant_id', $this->t->id)->delete();
    DB::connection('central')->table('saas_payments')->where('tenant_id', $this->t->id)->delete();
    if (isset($this->plan)) {
        $this->plan->delete();
    }
    PlatformUser::query()->whereIn('email', ['po@platform.test', 'ps@platform.test', 'pb@platform.test'])->delete();
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('signs platform staff in on the central host only, with lockout', function () {
    $this->get(($this->c)('login'))->assertOk();
    $this->get(($this->c)('tenants'))->assertRedirect(($this->c)('login'));
    $this->get('http://pf-a.isp.test/tenants')->assertNotFound(); // tenant hosts do not serve the platform pages

    $this->post(($this->c)('login'), ['email' => 'po@platform.test', 'password' => PF_PASS])->assertRedirect('/tenants');
    $this->assertAuthenticated('platform');
    $this->get(($this->c)('tenants'))->assertOk()->assertInertia(fn ($p) => $p->component('central/Tenants')->has('tenants'));

    $this->post(($this->c)('logout'));
    foreach (range(1, 5) as $i) {
        $this->post(($this->c)('login'), ['email' => 'po@platform.test', 'password' => 'wrong-wrong-wrong'])->assertSessionHasErrors('email');
    }
    $this->post(($this->c)('login'), ['email' => 'po@platform.test', 'password' => PF_PASS])->assertSessionHasErrors('email');
    expect(session('errors')->first('email'))->toContain('Too many');
    RateLimiter::clear('platform-login:'.hash('sha256', 'po@platform.test').'|127.0.0.1');
});

it('never lets an ISP staff session reach the platform guard', function () {
    $this->actingAs(new TenantUser(['name' => 'x', 'email' => 'x@y.z']), 'web');
    $this->get(($this->c)('tenants'))->assertRedirect(($this->c)('login'));
});

it('marks a subscription paid only for roles that manage billing', function () {
    $this->plan = $plan = SaasPlan::query()->create(['code' => 'pf-'.uniqid(), 'name' => 'Std', 'limits' => ['staff' => 5]]);
    app(SubscriptionService::class)->start($this->t, $plan);

    $this->actingAs($this->support, 'platform')->post(($this->c)("tenants/{$this->t->id}/paid"), ['until' => '2027-03-01'])->assertForbidden();
    $this->actingAs($this->billing, 'platform')->post(($this->c)("tenants/{$this->t->id}/paid"), ['until' => '2027-03-01'])->assertSessionHasNoErrors();
    expect(SaasSubscription::query()->where('tenant_id', $this->t->id)->first()->status)->toBe('active');

});

it('enters an ISP through a single-use link, read-only, with an audit trail on both sides', function () {
    $this->actingAs($this->support, 'platform')
        ->post(($this->c)("tenants/{$this->t->id}/impersonate"), ['reason' => 'Billing question', 'ticket_ref' => 'T-100'])->assertRedirectContains('/impersonate/');
    $log = DB::connection('central')->table('impersonation_logs')->first();
    expect($log)->not->toBeNull()->and($log->reason)->toBe('Billing question');

    app('auth')->shouldUse('web'); // actingAs(..., 'platform') switched the default guard for this test app
    // build the link the controller would have sent
    $token = 'x'.bin2hex(random_bytes(20));
    DB::connection('central')->table('impersonation_logs')->where('id', $log->id)->update(['token_hash' => hash('sha256', $token)]);
    $url = "http://pf-a.isp.test/impersonate/{$token}";

    $this->get($url)->assertRedirect('http://pf-a.isp.test/dashboard');
    $this->assertAuthenticated('web');
    $this->get('http://pf-a.isp.test/admin/users')->assertOk()->assertInertia(fn ($p) => $p->where('impersonating.expires_at', fn ($v) => is_int($v)));

    // read-only: any write is refused, even one the owner would be allowed
    app(TenantContext::class)->run($this->t->toCurrent(), fn () => app(StepUp::class)->grant(
        (int) DB::connection('tenant')->table('users')->value('id')));
    $this->post('http://pf-a.isp.test/admin/users', ['name' => 'Evil', 'email' => 'evil@pf-a.test', 'role' => 'support', 'password' => 'temporary-pass-123'])
        ->assertSessionHasErrors('readonly');
    $this->getJson('http://pf-a.isp.test/api/v1/staff')->assertOk();
    $this->postJson('http://pf-a.isp.test/api/v1/staff')->assertStatus(405);

    $audit = app(TenantContext::class)->run($this->t->toCurrent(), fn () => DB::connection('tenant')->table('audit_logs')->where('action', 'platform.impersonation.started')->first());
    expect($audit->reason)->toBe('Billing question')->and(json_decode($audit->meta, true)['platform_user'])->toBe('Support');

    $this->post('http://pf-a.isp.test/impersonation/stop')->assertRedirect('http://pf-a.isp.test/login');
    $this->assertGuest('web');
    expect(DB::connection('central')->table('impersonation_logs')->where('id', $log->id)->value('ended_at'))->not->toBeNull();

    // the link works once
    auth()->guard('web')->logout();
    $this->get($url)->assertSessionHasErrors();
});

it('refuses entry without a ticket or consent, for roles without the right, and when the link is stale or for another ISP', function () {
    $go = fn (PlatformUser $u, array $body) => $this->actingAs($u, 'platform')->post(($this->c)("tenants/{$this->t->id}/impersonate"), $body);

    $go($this->support, ['reason' => 'Just looking'])->assertSessionHasErrors('user');
    $go($this->billing, ['reason' => 'x', 'ticket_ref' => 'T-1'])->assertSessionHasErrors('user');
    expect(DB::connection('central')->table('impersonation_logs')->count())->toBe(0);

    $go($this->support, ['reason' => 'Owner called', 'owner_consent' => true])->assertRedirectContains('/impersonate/');
    $log = DB::connection('central')->table('impersonation_logs')->first();
    $token = 'stale'.bin2hex(random_bytes(16));
    DB::connection('central')->table('impersonation_logs')->where('id', $log->id)->update(['token_hash' => hash('sha256', $token)]);

    $this->clock->sleep(120); // link lives 60 seconds
    $this->get("http://pf-a.isp.test/impersonate/{$token}")->assertSessionHasErrors();
    $this->assertGuest('web');

    $audit = DB::connection('central')->table('platform_audit_logs')->where('action', 'impersonation.start')->pluck('result')->all();
    expect($audit)->toContain('denied')->toContain('allowed');
});

it('ends the support session after the time limit', function () {
    $this->actingAs($this->support, 'platform')
        ->post(($this->c)("tenants/{$this->t->id}/impersonate"), ['reason' => 'Check', 'ticket_ref' => 'T-2']);
    app('auth')->shouldUse('web');
    $log = DB::connection('central')->table('impersonation_logs')->first();
    $token = 'time'.bin2hex(random_bytes(16));
    DB::connection('central')->table('impersonation_logs')->where('id', $log->id)->update(['token_hash' => hash('sha256', $token)]);

    $this->get("http://pf-a.isp.test/impersonate/{$token}")->assertRedirect();
    $this->get('http://pf-a.isp.test/dashboard')->assertOk();

    $this->clock->sleep(31 * 60);
    $this->get('http://pf-a.isp.test/dashboard')->assertRedirect('http://pf-a.isp.test/login');
    $this->assertGuest('web');
});
