<?php

declare(strict_types=1);

use App\Domain\Auth\Http\EnsureSessionIsValid;
use App\Domain\Auth\TenantUser;
use App\Domain\Auth\UserAdministration;
use App\Domain\Permissions\PermissionException;
use App\Domain\Permissions\StepUp;
use App\Domain\Tenancy\Http\IdentifyTenant;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

function uaTenant(string $slug): Tenant
{
    return app(TenantRegistrar::class)->register(strtoupper($slug), $slug, new ProvisioningInput('Boss', "boss@{$slug}.test", Hash::make('correct-horse-battery')))->refresh();
}

function uaIn(Tenant $t, Closure $fn): mixed
{
    return app(TenantContext::class)->run($t->toCurrent(), $fn);
}

beforeEach(function () {
    config(['cache.default' => 'database']);
    app()->instance(ClockInterface::class, new MockClock('2026-12-06 08:00:00 UTC'));
    $this->t = uaTenant('ua-a');
    $this->owner = uaIn($this->t, fn () => TenantUser::query()->where('email', 'boss@ua-a.test')->firstOrFail());
    $this->session = [EnsureSessionIsValid::SESSION_TENANT => $this->t->uuid];
    $this->url = fn (string $p) => 'http://ua-a.isp.test/'.$p;
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('asks for the password again before changing staff, then creates a user who must change it', function () {
    $post = fn () => $this->actingAs($this->owner)->withSession($this->session)
        ->post(($this->url)('admin/users'), ['name' => 'Rina', 'phone' => '01811111111', 'email' => 'Rina@ua-a.test', 'role' => 'support', 'password' => 'temporary-pass-123']);

    $post()->assertSessionHasErrors('step_up');
    expect(uaIn($this->t, fn () => DB::connection('tenant')->table('users')->where('email', 'rina@ua-a.test')->exists()))->toBeFalse();

    uaIn($this->t, fn () => app(StepUp::class)->grant($this->owner->id));
    $post()->assertSessionHasNoErrors();

    $row = uaIn($this->t, fn () => DB::connection('tenant')->table('users')->where('email', 'rina@ua-a.test')->first());
    expect((bool) $row->must_change_password)->toBeTrue()->and($row->status)->toBe('active');
});

it('lists staff with their roles and shows the audit log to an owner', function () {
    $this->actingAs($this->owner)->withSession($this->session)->get(($this->url)('admin/users'))
        ->assertInertia(fn ($p) => $p->component('admin/Users')->has('users', 1)->has('options.roles'));
    $this->actingAs($this->owner)->withSession($this->session)->get(($this->url)('admin/audit'))
        ->assertInertia(fn ($p) => $p->component('admin/Audit')->has('logs'));
});

it('forbids staff without users.manage', function () {
    $low = uaIn($this->t, function () {
        $id = DB::connection('tenant')->table('users')->insertGetId(['name' => 'S', 'email' => 's@ua-a.test', 'password' => Hash::make('x-long-password-1')]);
        DB::connection('tenant')->table('user_roles')->insert(['user_id' => $id, 'role_id' => DB::connection('tenant')->table('roles')->where('code', 'support')->value('id')]);
        DB::connection('tenant')->table('user_scopes')->insert(['user_id' => $id, 'role_id' => DB::connection('tenant')->table('roles')->where('code', 'support')->value('id'), 'scope_type' => 'all', 'scope_id' => 0]);

        return TenantUser::query()->findOrFail($id);
    });
    $this->actingAs($low)->withSession($this->session)->get(($this->url)('admin/users'))->assertForbidden();
});

it('disables and re-enables a user, but never the last owner or oneself', function () {
    uaIn($this->t, fn () => app(StepUp::class)->grant($this->owner->id));
    $this->actingAs($this->owner)->withSession($this->session)->post(($this->url)('admin/users'), ['name' => 'Rina', 'phone' => '01811111111', 'email' => 'rina@ua-a.test', 'role' => 'manager', 'password' => 'temporary-pass-123']);
    $rina = uaIn($this->t, fn () => TenantUser::query()->where('email', 'rina@ua-a.test')->firstOrFail());

    $this->actingAs($this->owner)->withSession($this->session)->patch(($this->url)("admin/users/{$rina->id}/status"), ['active' => false])->assertSessionHasNoErrors();
    expect(uaIn($this->t, fn () => TenantUser::query()->find($rina->id)->status))->toBe('disabled');

    $this->actingAs($this->owner)->withSession($this->session)->patch(($this->url)("admin/users/{$this->owner->id}/status"), ['active' => false])
        ->assertSessionHasErrors('user');

    $this->actingAs($this->owner)->withSession($this->session)->patch(($this->url)("admin/users/{$rina->id}/status"), ['active' => true]);
    expect(uaIn($this->t, fn () => TenantUser::query()->find($rina->id)->status))->toBe('active');
});

it('resets a password and forces a change; a manager cannot touch the owner', function () {
    uaIn($this->t, fn () => app(StepUp::class)->grant($this->owner->id));
    $this->actingAs($this->owner)->withSession($this->session)->post(($this->url)('admin/users'), ['name' => 'Mgr', 'phone' => '01822222222', 'email' => 'mgr@ua-a.test', 'role' => 'manager', 'password' => 'temporary-pass-123']);
    $mgr = uaIn($this->t, fn () => TenantUser::query()->where('email', 'mgr@ua-a.test')->firstOrFail());

    $this->actingAs($this->owner)->withSession($this->session)->put(($this->url)("admin/users/{$mgr->id}/password"), ['password' => 'another-temp-pass-9'])->assertSessionHasNoErrors();
    $row = uaIn($this->t, fn () => DB::connection('tenant')->table('users')->find($mgr->id));
    expect(Hash::check('another-temp-pass-9', $row->password))->toBeTrue()->and((bool) $row->must_change_password)->toBeTrue();

    uaIn($this->t, fn () => app(StepUp::class)->grant($mgr->id));
    expect(fn () => uaIn($this->t, fn () => app(UserAdministration::class)->resetPassword($mgr->id, $this->owner->id, 'x-long-password-12')))
        ->toThrow(PermissionException::class);
});

it('gives a scoped role, shows it, and takes it away again', function () {
    uaIn($this->t, fn () => app(StepUp::class)->grant($this->owner->id));
    $branch = uaIn($this->t, fn () => DB::connection('tenant')->table('branches')->insertGetId(['code' => 'DHK', 'name' => 'Dhaka', 'is_active' => true]));
    $this->actingAs($this->owner)->withSession($this->session)->post(($this->url)('admin/users'), ['name' => 'Rina', 'phone' => '01811111111', 'email' => 'rina@ua-a.test', 'role' => 'support', 'password' => 'temporary-pass-123']);
    $rina = uaIn($this->t, fn () => TenantUser::query()->where('email', 'rina@ua-a.test')->firstOrFail());

    $this->actingAs($this->owner)->withSession($this->session)->post(($this->url)("admin/users/{$rina->id}/roles"), ['role' => 'collector', 'scope_type' => 'branch', 'scope_id' => $branch])
        ->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->withSession($this->session)->get(($this->url)('admin/users'))
        ->assertInertia(fn ($p) => $p->where('users.1.roles.1.scopes.0', 'branch: Dhaka'));
    // a branch scope without an id is refused
    $this->actingAs($this->owner)->withSession($this->session)->post(($this->url)("admin/users/{$rina->id}/roles"), ['role' => 'operator', 'scope_type' => 'branch'])
        ->assertSessionHasErrors('scope_id');

    $this->actingAs($this->owner)->withSession($this->session)->delete(($this->url)("admin/users/{$rina->id}/roles/collector"))->assertSessionHasNoErrors();
    expect(uaIn($this->t, fn () => DB::connection('tenant')->table('user_scopes')->where('user_id', $rina->id)->where('scope_type', 'branch')->count()))->toBe(0);
});

it('shows the role matrix and lets only custom roles be edited', function () {
    uaIn($this->t, fn () => app(StepUp::class)->grant($this->owner->id));
    $this->actingAs($this->owner)->withSession($this->session)->get(($this->url)('admin/roles?role=manager'))
        ->assertInertia(fn ($p) => $p->component('admin/Roles')->where('role.code', 'manager')->where('role.is_system', true)->has('roles', 9)->has('role.modules')->has('role.limits'));

    $this->actingAs($this->owner)->withSession($this->session)->post(($this->url)('admin/roles'), ['from' => 'support', 'code' => 'night_desk', 'name' => 'Night desk'])->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->withSession($this->session)->put(($this->url)('admin/roles/night_desk/permission'), ['permission' => 'packages.view', 'grade' => 'view'])->assertSessionHasNoErrors();
    expect(uaIn($this->t, fn () => DB::connection('tenant')->table('role_permissions')->join('roles', 'roles.id', '=', 'role_permissions.role_id')
        ->where('roles.code', 'night_desk')->where('permission', 'packages.view')->value('grade')))->toBe('view');
    $this->actingAs($this->owner)->withSession($this->session)->put(($this->url)('admin/roles/night_desk/permission'), ['permission' => 'packages.view', 'grade' => ''])->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->withSession($this->session)->put(($this->url)('admin/roles/night_desk/limit'), ['key' => 'promise_days', 'value' => 2])->assertSessionHasNoErrors();

    // a system template is not editable
    $this->actingAs($this->owner)->withSession($this->session)->put(($this->url)('admin/roles/manager/permission'), ['permission' => 'packages.view', 'grade' => 'view'])->assertSessionHasErrors();
});

it('works out which ISP a request belongs to before it looks the signed-in user up', function () {
    // tests sign in with actingAs, which hides this; a real browser session loads the user from the tenant DB
    $order = array_values(app(Kernel::class)->getMiddlewarePriority());
    expect(array_search(IdentifyTenant::class, $order, true))
        ->toBeLessThan(array_search(AuthenticatesRequests::class, $order, true));
});
