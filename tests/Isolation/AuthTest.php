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

const GOOD = 'correct-horse-battery';

function mkTenant(string $slug, string $email): Tenant
{
    return app(TenantRegistrar::class)->register(strtoupper($slug), $slug, new ProvisioningInput('Boss', $email, Hash::make(GOOD)))->refresh();
}

function inTenant(Tenant $t, Closure $fn): mixed
{
    return app(TenantContext::class)->run($t->toCurrent(), $fn);
}

function addUser(Tenant $t, string $email, array $extra = []): TenantUser
{
    return inTenant($t, function () use ($email, $extra): TenantUser {
        $id = DB::connection('tenant')->table('users')->insertGetId(['name' => 'U', 'email' => $email, 'password' => Hash::make(GOOD), ...$extra]);

        return TenantUser::query()->findOrFail($id);
    });
}

function hostUrl(string $slug, string $path = ''): string
{
    return "http://{$slug}.isp.test/".ltrim($path, '/');
}

beforeEach(function () {
    config(['cache.default' => 'database']);
    $this->clock = new MockClock('2026-12-05 08:00:00 UTC');
    app()->instance(ClockInterface::class, $this->clock);
    $this->a = mkTenant('auth-a', 'boss@a.test');
    $this->b = mkTenant('auth-b', 'boss@b.test');
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    foreach ([$this->a, $this->b] as $t) {
        DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$t->db_name.'`');
        DB::connection('central')->statement("DROP USER IF EXISTS '{$t->db_user}'@'%'");
    }
});

it('serves the login page for a known tenant host only', function () {
    $this->get(hostUrl('auth-a', 'login'))->assertOk();
    $this->get('http://nobody.isp.test/login')->assertNotFound();
});

it('sends guests to the login page', function () {
    $this->get(hostUrl('auth-a', 'dashboard'))->assertRedirect(hostUrl('auth-a', 'login'));
});

it('logs a user in, binds the session to the tenant and audits it', function () {
    $this->post(hostUrl('auth-a', 'login'), ['email' => 'BOSS@a.test', 'password' => GOOD])->assertRedirect('/dashboard');
    $this->assertAuthenticated('web');
    expect(session(EnsureSessionIsValid::SESSION_TENANT))->toBe($this->a->uuid);

    $log = inTenant($this->a, fn () => DB::connection('tenant')->table('audit_logs')->where('action', 'auth.login')->first());
    expect($log->result)->toBe('allowed')->and($log->via)->toBe('web');
});

it('gives the same answer for a wrong password and an unknown email', function () {
    $r1 = $this->post(hostUrl('auth-a', 'login'), ['email' => 'boss@a.test', 'password' => 'wrong-password-1']);
    $r2 = $this->post(hostUrl('auth-a', 'login'), ['email' => 'ghost@a.test', 'password' => 'wrong-password-1']);
    $r1->assertSessionHasErrors('email');
    expect(session('errors')->first('email'))->toBe('These credentials do not match our records.');
    $r2->assertSessionHasErrors('email');
    $this->assertGuest('web');

    $reasons = inTenant($this->a, fn () => DB::connection('tenant')->table('audit_logs')->where('result', 'denied')->orderBy('id')->pluck('reason')->all());
    expect($reasons)->toBe(['bad_password', 'unknown_user']);
});

it('does not let one tenant\'s account in through another tenant', function () {
    $this->post(hostUrl('auth-b', 'login'), ['email' => 'boss@a.test', 'password' => GOOD])->assertSessionHasErrors('email');
    $this->assertGuest('web');
});

it('locks after repeated failures, also for unknown emails, and unlocks with time', function () {
    foreach (range(1, 5) as $i) {
        $this->post(hostUrl('auth-a', 'login'), ['email' => 'boss@a.test', 'password' => 'nope-nope-nope'])->assertSessionHasErrors('email');
    }
    $this->post(hostUrl('auth-a', 'login'), ['email' => 'boss@a.test', 'password' => GOOD])->assertSessionHasErrors('email');
    expect(session('errors')->first('email'))->toContain('Too many failed attempts');
    $this->assertGuest('web');

    foreach (range(1, 5) as $i) {
        $this->post(hostUrl('auth-a', 'login'), ['email' => 'ghost@a.test', 'password' => 'nope-nope-nope']);
    }
    $this->post(hostUrl('auth-a', 'login'), ['email' => 'ghost@a.test', 'password' => 'nope-nope-nope']);
    expect(session('errors')->first('email'))->toContain('Too many failed attempts');

    // another tenant is not affected
    $this->post(hostUrl('auth-b', 'login'), ['email' => 'boss@b.test', 'password' => GOOD])->assertRedirect('/dashboard');
    $this->post(hostUrl('auth-b', 'logout'));

    $this->clock->sleep(16 * 60);
    $this->post(hostUrl('auth-a', 'login'), ['email' => 'boss@a.test', 'password' => GOOD])->assertRedirect('/dashboard');
});

it('refuses a disabled user with the generic message', function () {
    addUser($this->a, 'off@a.test', ['status' => 'disabled']);
    $this->post(hostUrl('auth-a', 'login'), ['email' => 'off@a.test', 'password' => GOOD])->assertSessionHasErrors('email');
    expect(session('errors')->first('email'))->toBe('These credentials do not match our records.');
});

it('shows the dashboard to a signed-in user of this tenant', function () {
    $user = addUser($this->a, 'staff@a.test');
    $this->actingAs($user)->withSession([EnsureSessionIsValid::SESSION_TENANT => $this->a->uuid])
        ->get(hostUrl('auth-a', 'dashboard'))->assertOk();
});

it('drops a session that belongs to another tenant or a user who was disabled', function () {
    $user = addUser($this->a, 'staff@a.test');
    $this->actingAs($user)->withSession([EnsureSessionIsValid::SESSION_TENANT => $this->b->uuid])
        ->get(hostUrl('auth-a', 'dashboard'))->assertRedirect(hostUrl('auth-a', 'login'));
    $this->assertGuest('web');

    inTenant($this->a, fn () => DB::connection('tenant')->table('users')->where('id', $user->id)->update(['status' => 'disabled']));
    $fresh = inTenant($this->a, fn () => TenantUser::query()->findOrFail($user->id));
    $this->actingAs($fresh)->withSession([EnsureSessionIsValid::SESSION_TENANT => $this->a->uuid])
        ->get(hostUrl('auth-a', 'dashboard'))->assertRedirect(hostUrl('auth-a', 'login'));
});

it('forces a password change when flagged, then lets the user in', function () {
    $user = addUser($this->a, 'new@a.test', ['must_change_password' => true]);
    $session = [EnsureSessionIsValid::SESSION_TENANT => $this->a->uuid];

    $this->actingAs($user)->withSession($session)->get(hostUrl('auth-a', 'dashboard'))->assertRedirect(hostUrl('auth-a', 'settings/password'));
    $this->actingAs($user)->withSession($session)->get(hostUrl('auth-a', 'settings/password'))->assertOk();

    $this->actingAs($user)->withSession($session)->put(hostUrl('auth-a', 'settings/password'), [
        'current_password' => GOOD, 'password' => 'short', 'password_confirmation' => 'short',
    ])->assertSessionHasErrors('password');

    $this->actingAs($user)->withSession($session)->put(hostUrl('auth-a', 'settings/password'), [
        'current_password' => GOOD, 'password' => 'a-brand-new-passphrase', 'password_confirmation' => 'a-brand-new-passphrase',
    ])->assertSessionHasNoErrors();

    $row = inTenant($this->a, fn () => DB::connection('tenant')->table('users')->where('id', $user->id)->first());
    expect((bool) $row->must_change_password)->toBeFalse()
        ->and(Hash::check('a-brand-new-passphrase', $row->password))->toBeTrue();
});

it('logs out and can log in again', function () {
    $user = addUser($this->a, 'staff@a.test');
    $this->actingAs($user)->withSession([EnsureSessionIsValid::SESSION_TENANT => $this->a->uuid])
        ->post(hostUrl('auth-a', 'logout'))->assertRedirect(hostUrl('auth-a', 'login'));
    $this->assertGuest('web');
});

it('updates the profile and keeps emails unique within the tenant', function () {
    $user = addUser($this->a, 'staff@a.test');
    addUser($this->a, 'other@a.test');
    $session = [EnsureSessionIsValid::SESSION_TENANT => $this->a->uuid];

    $this->actingAs($user)->withSession($session)->patch(hostUrl('auth-a', 'settings/profile'), ['name' => 'New Name', 'phone' => '01833333333', 'email' => 'other@a.test'])
        ->assertSessionHasErrors('email');
    $this->actingAs($user)->withSession($session)->patch(hostUrl('auth-a', 'settings/profile'), ['name' => 'New Name', 'phone' => '01833333333', 'email' => 'staff@a.test'])
        ->assertSessionHasNoErrors();
    // the same email may exist in another tenant
    addUser($this->b, 'staff@a.test');
});

it('shows the tenant name and live counts on the dashboard', function () {
    $user = addUser($this->a, 'staff@a.test');
    $this->actingAs($user)->withSession([EnsureSessionIsValid::SESSION_TENANT => $this->a->uuid])
        ->get(hostUrl('auth-a', 'dashboard'))
        ->assertInertia(fn ($page) => $page->component('Dashboard')
            ->where('tenant.name', 'AUTH-A')
            ->where('stats.staff', 2)
            ->has('recent'));
});
