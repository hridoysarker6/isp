<?php

declare(strict_types=1);

use App\Domain\Platform\PlatformUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
    config(['cache.default' => 'database', 'tenancy.central_host' => 'admin.isp.test']);
    $mk = fn (string $role) => PlatformUser::query()->create(['name' => ucfirst($role), 'email' => "{$role}@ps.test", 'role' => $role, 'password' => 'platform-pass-12345', 'status' => 'active']);
    $this->owner = $mk('owner');
    $this->support = $mk('support');
    $this->billing = $mk('billing');
    $this->c = fn (string $p = '') => 'http://admin.isp.test/'.ltrim($p, '/');
});

afterEach(function () {
    DB::connection('central')->table('platform_audit_logs')->delete();
    PlatformUser::query()->where('email', 'like', '%@ps.test')->delete();
});

it('lets only an owner open the staff list, and shows each role what it may do in the menu', function () {
    $this->actingAs($this->support, 'platform')->get(($this->c)('staff'))->assertForbidden();
    $this->actingAs($this->billing, 'platform')->get(($this->c)('staff'))->assertForbidden();

    $this->actingAs($this->owner, 'platform')->get(($this->c)('staff'))->assertOk()->assertInertia(fn ($p) => $p->component('central/Staff')->has('staff', 3)->has('roles', 4));

    $perms = fn ($who) => $this->actingAs($this->{$who}, 'platform')->get(($this->c)('dashboard'))->viewData('page')['props']['permissions'];
    expect($perms('owner'))->toContain('staff.manage', 'saas.manage')
        ->and($perms('billing'))->toContain('saas.manage')->not->toContain('staff.manage')
        ->and($perms('support'))->toBe(['tenants.view', 'impersonate']);
});

it('adds a person with a strong password, and refuses a weak one, a repeat email or an unknown role', function () {
    $post = fn (array $d) => $this->actingAs($this->owner, 'platform')->post(($this->c)('staff'), $d + ['name' => 'New One', 'email' => 'new@ps.test', 'role' => 'support', 'password' => 'a-long-enough-pass']);

    $post(['password' => 'short'])->assertSessionHasErrors('password');
    $post(['role' => 'god'])->assertSessionHasErrors('role');
    $post(['email' => 'SUPPORT@ps.test'])->assertSessionHasErrors('email');
    expect(PlatformUser::query()->where('email', 'new@ps.test')->exists())->toBeFalse();

    $post([])->assertSessionHasNoErrors();
    $new = PlatformUser::query()->where('email', 'new@ps.test')->firstOrFail();
    expect($new->role)->toBe('support')->and($new->status)->toBe('active')->and(Hash::check('a-long-enough-pass', $new->password))->toBeTrue();
    expect(DB::connection('central')->table('platform_audit_logs')->where('action', 'platform.staff_create')->exists())->toBeTrue();

    $this->actingAs($this->support, 'platform')->post(($this->c)('staff'), ['name' => 'X', 'email' => 'x@ps.test', 'role' => 'owner', 'password' => 'a-long-enough-pass'])->assertForbidden();
});

it('never lets an owner change themself, and never leaves the platform without an active owner', function () {
    $edit = fn ($by, $target, array $d) => $this->actingAs($by, 'platform')->put(($this->c)("staff/{$target->id}"), $d + ['name' => $target->name, 'role' => $target->role, 'status' => $target->status]);

    // you cannot demote or switch off yourself, but you may rename yourself
    $edit($this->owner, $this->owner, ['role' => 'support'])->assertSessionHasErrors('role');
    $edit($this->owner, $this->owner, ['status' => 'disabled'])->assertSessionHasErrors('role');
    $edit($this->owner, $this->owner, ['name' => 'Renamed'])->assertSessionHasNoErrors();
    expect($this->owner->refresh()->name)->toBe('Renamed')->and($this->owner->role)->toBe('owner');

    // with a second active owner, the first may be demoted; a non-owner may not touch anyone
    $second = PlatformUser::query()->create(['name' => 'Second', 'email' => 'second@ps.test', 'role' => 'owner', 'password' => 'platform-pass-12345', 'status' => 'active']);
    $edit($this->billing, $second, ['status' => 'disabled'])->assertForbidden();
    $edit($second, $this->owner, ['role' => 'billing'])->assertSessionHasNoErrors();
    expect($this->owner->refresh()->role)->toBe('billing')->and(PlatformUser::query()->where('role', 'owner')->where('status', 'active')->count())->toBe(1);

    // the one active owner that is left cannot be switched off from the page, not even by themself
    $edit($second, $second, ['status' => 'disabled'])->assertSessionHasErrors('role');
    expect($second->refresh()->status)->toBe('active');
});

it('signs a switched-off person out on their next click and keeps them out', function () {
    $this->actingAs($this->support, 'platform')->get(($this->c)('dashboard'))->assertOk();

    $this->actingAs($this->owner, 'platform')->put(($this->c)("staff/{$this->support->id}"), ['name' => 'Support', 'role' => 'support', 'status' => 'disabled'])->assertSessionHasNoErrors();

    $this->actingAs($this->support->refresh(), 'platform')->get(($this->c)('dashboard'))->assertRedirect(($this->c)('login'));
    $this->post(($this->c)('login'), ['email' => 'support@ps.test', 'password' => 'platform-pass-12345'])->assertSessionHasErrors('email');
});

it('lets an owner set a new password for someone, and checks its strength', function () {
    $put = fn ($by, array $d) => $this->actingAs($by, 'platform')->put(($this->c)("staff/{$this->support->id}/password"), $d);

    $put($this->billing, ['password' => 'brand-new-password-1'])->assertForbidden();
    $put($this->owner, ['password' => 'tooshort'])->assertSessionHasErrors('password');
    expect(Hash::check('platform-pass-12345', $this->support->refresh()->password))->toBeTrue();

    $put($this->owner, ['password' => 'brand-new-password-1'])->assertSessionHasNoErrors();
    expect(Hash::check('brand-new-password-1', $this->support->refresh()->password))->toBeTrue();
    expect(DB::connection('central')->table('platform_audit_logs')->where('action', 'platform.staff_password_reset')->exists())->toBeTrue();
});

it('lets any staff member change their own password, after proving the old one', function () {
    $put = fn (array $d) => $this->actingAs($this->support, 'platform')->put(($this->c)('account/password'), $d);

    $this->actingAs($this->support, 'platform')->get(($this->c)('account'))->assertOk()->assertInertia(fn ($p) => $p->component('central/Account')->where('me.email', 'support@ps.test'));

    $put(['current_password' => 'wrong-password-123', 'password' => 'brand-new-password-1', 'password_confirmation' => 'brand-new-password-1'])->assertSessionHasErrors('current_password');
    $put(['current_password' => 'platform-pass-12345', 'password' => 'brand-new-password-1', 'password_confirmation' => 'different-password-9'])->assertSessionHasErrors('password');
    $put(['current_password' => 'platform-pass-12345', 'password' => 'short', 'password_confirmation' => 'short'])->assertSessionHasErrors('password');
    $put(['current_password' => 'platform-pass-12345', 'password' => 'platform-pass-12345', 'password_confirmation' => 'platform-pass-12345'])->assertSessionHasErrors('password');
    expect(Hash::check('platform-pass-12345', $this->support->refresh()->password))->toBeTrue();

    $put(['current_password' => 'platform-pass-12345', 'password' => 'brand-new-password-1', 'password_confirmation' => 'brand-new-password-1'])->assertSessionHasNoErrors();
    expect(Hash::check('brand-new-password-1', $this->support->refresh()->password))->toBeTrue();

    // the new one signs in; the old one no longer does
    $this->post(($this->c)('login'), ['email' => 'support@ps.test', 'password' => 'platform-pass-12345'])->assertSessionHasErrors('email');
    $this->post(($this->c)('login'), ['email' => 'support@ps.test', 'password' => 'brand-new-password-1'])->assertSessionHasNoErrors();

    $this->actingAs($this->support, 'platform')->put(($this->c)('account'), ['name' => 'Support Person'])->assertSessionHasNoErrors();
    expect($this->support->refresh()->name)->toBe('Support Person');
});
