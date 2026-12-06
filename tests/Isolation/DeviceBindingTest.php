<?php

declare(strict_types=1);

use App\Domain\Auth\Devices;
use App\Domain\Auth\Http\EnsureSessionIsValid;
use App\Domain\Auth\TenantUser;
use App\Domain\Auth\UserAdministration;
use App\Domain\Collector\Collectors;
use App\Domain\Permissions\AccessDenied;
use App\Domain\Permissions\PermissionException;
use App\Domain\Permissions\StepUp;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

function dvIn(object $t, Closure $fn): mixed
{
    return app(TenantContext::class)->run($t->toCurrent(), $fn);
}

beforeEach(function () {
    config(['cache.default' => 'database']);
    $this->t = app(TenantRegistrar::class)->register('DV', 'dv-a', new ProvisioningInput('Boss', 'boss@dv-a.test', Hash::make('correct-horse-battery')))->refresh();
    $this->session = [EnsureSessionIsValid::SESSION_TENANT => $this->t->uuid];
    $this->url = fn (string $p) => 'http://dv-a.isp.test/'.$p;
    dvIn($this->t, function () {
        $this->owner = (int) TenantUser::query()->where('email', 'boss@dv-a.test')->value('id');
        app(StepUp::class)->grant($this->owner);
        $admins = app(UserAdministration::class);
        $this->c1 = (int) $admins->create($this->owner, 'Col One', 'c1@dv-a.test', 'collector', 'Temp-pass-12345')['id'];
        $this->c2 = (int) $admins->create($this->owner, 'Col Two', 'c2@dv-a.test', 'collector', 'Temp-pass-12345')['id'];
        DB::connection('tenant')->table('users')->whereIn('id', [$this->c1, $this->c2])->update(['must_change_password' => false]);
        app(Collectors::class)->enrol($this->owner, $this->c1, 0); // the field app opens only for an enrolled collector
    });
    $this->as = fn (int $id) => dvIn($this->t, fn () => TenantUser::query()->findOrFail($id));
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('keeps a collector out of the field app until the ISP approves the phone, and binds the phone to that person', function () {
    $u = ($this->as)($this->c1);

    // no phone yet: sent to the page that adds it
    $this->actingAs($u)->withSession($this->session)->get(($this->url)('collector'))->assertRedirect(($this->url)('collector/device'));
    $this->actingAs($u)->withSession($this->session)->get(($this->url)('collector/device'))->assertOk()->assertInertia(fn ($p) => $p->component('collector/Device')->where('state', 'none'));

    // asking sets the secret cookie (httpOnly) and leaves the phone waiting
    $res = $this->actingAs($u)->withSession($this->session)->post(($this->url)('collector/device'), ['label' => 'Rafiq Redmi']);
    $res->assertRedirect(($this->url)('collector/device'));
    expect($res->getCookie(Devices::COOKIE, false)?->isHttpOnly())->toBeTrue();
    $id = (int) dvIn($this->t, fn () => DB::connection('tenant')->table('user_devices')->where('user_id', $this->c1)->value('id'));
    $secret = dvIn($this->t, fn () => app(Devices::class)->request($this->c1, 'Second phone', 'UA'));

    // a waiting phone is not enough
    $this->actingAs($u)->withSession($this->session)->withCookie(Devices::COOKIE, $secret)->get(($this->url)('collector'))->assertRedirect(($this->url)('collector/device'));

    // the person cannot approve their own phone, and a collector has no say in it at all
    expect(fn () => dvIn($this->t, fn () => app(Devices::class)->approve($this->c1, $id)))->toThrow(AccessDenied::class);
    $second = (int) dvIn($this->t, fn () => DB::connection('tenant')->table('user_devices')->where('user_id', $this->c1)->orderByDesc('id')->value('id'));
    dvIn($this->t, fn () => app(Devices::class)->approve($this->owner, $second));

    $this->actingAs($u)->withSession($this->session)->withCookie(Devices::COOKIE, $secret)->get(($this->url)('collector'))->assertOk()->assertInertia(fn ($p) => $p->component('collector/Home'));

    // the same secret on another person's login does not work, and neither does a made-up one
    $this->flushSession();
    $this->actingAs(($this->as)($this->c2))->withSession($this->session)->withCookie(Devices::COOKIE, $secret)->get(($this->url)('collector'))->assertRedirect(($this->url)('collector/device'));
    $this->flushSession();
    $this->actingAs($u)->withSession($this->session)->withCookie(Devices::COOKIE, 'not-a-real-secret')->get(($this->url)('collector'))->assertRedirect(($this->url)('collector/device'));

    // turning the phone off closes the door at once
    $this->flushSession();
    dvIn($this->t, fn () => app(Devices::class)->revoke($this->owner, $second));
    $this->actingAs($u)->withSession($this->session)->withCookie(Devices::COOKIE, $secret)->get(($this->url)('collector'))->assertRedirect(($this->url)('collector/device'));
    $this->actingAs($u)->withSession($this->session)->withCookie(Devices::COOKIE, $secret)->get(($this->url)('collector/device'))->assertInertia(fn ($p) => $p->where('state', 'revoked'));
});

it('closes the field app and the phone list to everyone who is not a collector or an admin', function () {
    // the owner is not a collector, so the field app is closed to them
    $this->actingAs(($this->as)($this->owner))->withSession($this->session)->get(($this->url)('collector'))->assertForbidden();
    $this->flushSession();
    // a collector cannot see or decide on the phone list
    $this->actingAs(($this->as)($this->c1))->withSession($this->session)->get(($this->url)('admin/devices'))->assertForbidden();
    $this->flushSession();
    $this->actingAs(($this->as)($this->owner))->withSession($this->session)->get(($this->url)('admin/devices'))->assertOk()->assertInertia(fn ($p) => $p->component('admin/Devices'));
    // and a collector signing in lands on the field app
    $this->flushSession();
    $this->actingAs(($this->as)($this->c1))->withSession($this->session)->get(($this->url)('dashboard'))->assertRedirect(route('collector.home'));
});

it('limits how many phones one login can have waiting or approved', function () {
    dvIn($this->t, function () {
        $d = app(Devices::class);
        foreach (['A', 'B', 'C'] as $l) {
            $d->request($this->c1, $l, null);
        }
        expect(fn () => $d->request($this->c1, 'D', null))->toThrow(PermissionException::class);
        expect(fn () => $d->request($this->c1, '  ', null))->toThrow(PermissionException::class);
        // a revoked phone frees a place
        $id = (int) DB::connection('tenant')->table('user_devices')->where('label', 'A')->value('id');
        $d->revoke($this->owner, $id);
        $d->request($this->c1, 'D', null);
        expect(DB::connection('tenant')->table('user_devices')->where('user_id', $this->c1)->count())->toBe(4);
    });
});
