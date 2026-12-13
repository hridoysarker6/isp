<?php

declare(strict_types=1);

use App\Domain\Auth\Http\EnsureSessionIsValid;
use App\Domain\Auth\TenantUser;
use App\Domain\Auth\UserAdministration;
use App\Domain\Permissions\PermissionException;
use App\Domain\Permissions\StepUp;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

function mlIn(Tenant $t, Closure $fn): mixed
{
    return app(TenantContext::class)->run($t->toCurrent(), $fn);
}

beforeEach(function () {
    config(['cache.default' => 'database']);
    $this->t = app(TenantRegistrar::class)->register('ML', 'ml-a', new ProvisioningInput('Boss', 'boss@ml-a.test', Hash::make('correct-horse-battery'), '+880 1712-345678'))->refresh();
    $this->owner = mlIn($this->t, fn () => TenantUser::query()->where('email', 'boss@ml-a.test')->firstOrFail());
    mlIn($this->t, fn () => app(StepUp::class)->grant($this->owner->id));
    $this->url = fn (string $path) => 'http://ml-a.isp.test/'.$path;
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('signs in with the mobile number however it is typed, and still with the email', function () {
    expect($this->owner->phone)->toBe('01712345678');
    foreach (['01712345678', '+8801712345678', '০১৭১২-৩৪৫৬৭৮', 'boss@ml-a.test'] as $typed) {
        $this->flushSession();
        auth()->forgetGuards();
        $this->post(($this->url)('login'), ['email' => $typed, 'password' => 'correct-horse-battery'])->assertRedirect('/dashboard');
    }
    $this->flushSession();
    auth()->forgetGuards();
    $this->post(($this->url)('login'), ['email' => '01999999999', 'password' => 'correct-horse-battery'])->assertSessionHasErrors('email');
});

it('makes a login from a mobile number alone, and keeps numbers unique and valid', function () {
    mlIn($this->t, function () {
        $admin = app(UserAdministration::class);
        $made = $admin->create($this->owner->id, 'Rafiq', null, 'support', 'temporary-pass-123', '8801812345678');
        expect($made)->toMatchArray(['email' => null, 'phone' => '01812345678']);
        expect(fn () => $admin->create($this->owner->id, 'Twin', null, 'support', 'temporary-pass-123', '01812345678'))->toThrow(PermissionException::class)
            ->and(fn () => $admin->create($this->owner->id, 'Bad', null, 'support', 'temporary-pass-123', '12345'))->toThrow(PermissionException::class)
            ->and(fn () => $admin->create($this->owner->id, 'None', null, 'support', 'temporary-pass-123'))->toThrow(PermissionException::class);
        // two people without email do not collide
        $admin->create($this->owner->id, 'Salma', null, 'support', 'temporary-pass-123', '01912345678');

        $admin->setPhone($this->owner->id, $made['id'], '01812345679');
        expect(TenantUser::query()->find($made['id'])->phone)->toBe('01812345679')
            ->and(fn () => $admin->setPhone($this->owner->id, $made['id'], '01712345678'))->toThrow(PermissionException::class);
    });
    $this->post(($this->url)('login'), ['email' => '01812345679', 'password' => 'temporary-pass-123'])->assertRedirect();
    $this->assertAuthenticated('web');
});

it('asks for a mobile number on the forms and lets the email be empty', function () {
    $as = fn () => $this->actingAs($this->owner)->withSession([EnsureSessionIsValid::SESSION_TENANT => $this->t->uuid]);
    $as()->post(($this->url)('admin/users'), ['name' => 'No Phone', 'email' => 'x@ml-a.test', 'role' => 'support', 'password' => 'temporary-pass-123'])->assertSessionHasErrors('phone');
    mlIn($this->t, fn () => app(StepUp::class)->grant($this->owner->id));
    $as()->post(($this->url)('admin/users'), ['name' => 'Phone Only', 'phone' => '01612345678', 'email' => '', 'role' => 'support', 'password' => 'temporary-pass-123'])->assertSessionHasNoErrors();

    $as()->patch(($this->url)('settings/profile'), ['name' => 'Boss', 'phone' => '', 'email' => ''])->assertSessionHasErrors('phone');
    $as()->patch(($this->url)('settings/profile'), ['name' => 'Boss', 'phone' => '01612345678', 'email' => ''])->assertSessionHasErrors('phone'); // taken
    $as()->patch(($this->url)('settings/profile'), ['name' => 'Boss', 'phone' => '+8801512345678', 'email' => ''])->assertSessionHasNoErrors();
    mlIn($this->t, fn () => expect(TenantUser::query()->find($this->owner->id))->phone->toBe('01512345678')->email->toBeNull());
});
