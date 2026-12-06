<?php

declare(strict_types=1);

use App\Domain\Auth\Http\EnsureSessionIsValid;
use App\Domain\Auth\TenantUser;
use App\Domain\Payments\MoneyAccounts;
use App\Domain\Permissions\StepUp;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

beforeEach(function () {
    config(['cache.default' => 'database']);
    app()->instance(ClockInterface::class, new MockClock('2026-12-06 08:00:00 UTC'));
    $this->t = app(TenantRegistrar::class)->register('GW-A', 'gw-a', new ProvisioningInput('Boss', 'boss@gw-a.test', Hash::make('correct-horse-battery')))->refresh();
    $this->in = fn (Closure $fn) => app(TenantContext::class)->run($this->t->toCurrent(), $fn);
    $this->owner = ($this->in)(fn () => TenantUser::query()->firstOrFail());
    $this->account = ($this->in)(fn () => app(MoneyAccounts::class)->create($this->owner->id, 'bkash-main', 'bKash merchant', 'bkash'));
    $this->url = fn (string $p = 'admin/gateways') => 'http://gw-a.isp.test/'.$p;
    $this->as = fn () => $this->actingAs($this->owner)->withSession([EnsureSessionIsValid::SESSION_TENANT => $this->t->uuid]);
    $this->bkash = ['username' => 'merchant', 'password' => 'p4ss-SECRET', 'app_key' => 'key-1', 'app_secret' => 'sec-SECRET'];
    $this->save = fn (array $over = []) => ($this->as)()->put(($this->url)('admin/gateways/bkash'), $over + ['mode' => 'sandbox', 'money_account_id' => $this->account, 'values' => $this->bkash]);
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->table('gateway_webhook_routes')->where('tenant_id', $this->t->id)->delete();
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('asks for the password again, then stores the keys encrypted and never sends them back to the page', function () {
    ($this->save)()->assertSessionHasErrors('step_up');
    expect(($this->in)(fn () => DB::connection('tenant')->table('gateway_accounts')->count()))->toBe(0);

    ($this->in)(fn () => app(StepUp::class)->grant($this->owner->id));
    ($this->save)()->assertSessionHasNoErrors();

    $row = ($this->in)(fn () => DB::connection('tenant')->table('gateway_accounts')->first());
    expect($row->credentials_encrypted)->not->toContain('p4ss-SECRET')->not->toContain('sec-SECRET')->and((bool) $row->is_enabled)->toBeFalse();

    $page = ($this->as)()->get(($this->url)())->assertOk()->assertInertia(fn ($p) => $p->component('admin/Gateways')->has('gateways', 3)
        ->where('gateways.0.provider', 'bkash')->where('gateways.0.filled.password', true)->where('gateways.0.plain.username', 'merchant')->missing('gateways.0.plain.password'));
    expect(json_encode($page->viewData('page')['props']))->not->toContain('p4ss-SECRET')->not->toContain('sec-SECRET');
});

it('switches a provider on only after the saved keys passed a test, and off again when the keys change', function () {
    ($this->in)(fn () => app(StepUp::class)->grant($this->owner->id));
    ($this->save)();
    $enable = fn (bool $on = true) => ($this->as)()->patch(($this->url)('admin/gateways/bkash/enabled'), ['enabled' => $on]);

    $enable()->assertSessionHasErrors('user'); // not tested yet

    Http::fake(['*tokenized.sandbox.bka.sh*' => Http::response(['id_token' => 'abc'], 200)]);
    ($this->as)()->post(($this->url)('admin/gateways/bkash/test'))->assertSessionHas('gateway_test.ok', true);
    Http::assertSent(fn ($r) => $r->hasHeader('username', 'merchant') && $r['app_key'] === 'key-1');

    $enable()->assertSessionHasNoErrors();
    expect(($this->in)(fn () => (bool) DB::connection('tenant')->table('gateway_accounts')->value('is_enabled')))->toBeTrue();

    // a blank secret keeps the saved one; a new value switches the provider off until it is tested again
    ($this->save)(['values' => ['username' => 'merchant', 'password' => '', 'app_key' => 'key-1', 'app_secret' => '']])->assertSessionHasNoErrors();
    expect(($this->in)(fn () => (bool) DB::connection('tenant')->table('gateway_accounts')->value('is_enabled')))->toBeTrue();

    ($this->save)(['values' => ['app_key' => 'key-2'] + $this->bkash])->assertSessionHasNoErrors();
    expect(($this->in)(fn () => DB::connection('tenant')->table('gateway_accounts')->first()))->is_enabled->toEqual(0)->last_check_ok->toBeNull();
    $enable()->assertSessionHasErrors('user');
});

it('reports a refused or unreachable provider without switching anything on', function () {
    ($this->in)(fn () => app(StepUp::class)->grant($this->owner->id));
    ($this->save)();

    Http::fake(['*' => Http::response(['message' => 'bad'], 401)]);
    ($this->as)()->post(($this->url)('admin/gateways/bkash/test'))->assertSessionHas('gateway_test.ok', false);
    expect(($this->in)(fn () => DB::connection('tenant')->table('gateway_accounts')->value('last_check_ok')))->toEqual(0);

    Http::fake(fn () => throw new ConnectionException('timeout'));
    ($this->as)()->post(($this->url)('admin/gateways/bkash/test'))->assertSessionHas('gateway_test.message', 'Could not reach the provider. Try again in a minute.');
});

it('checks an SSLCommerz store with a read-only look-up and Nagad keys by shape', function () {
    ($this->in)(fn () => app(StepUp::class)->grant($this->owner->id));
    ($this->as)()->put(($this->url)('admin/gateways/sslcommerz'), ['mode' => 'live', 'money_account_id' => $this->account, 'values' => ['store_id' => 'shop1', 'store_password' => 'pw']]);
    Http::fake(['*securepay.sslcommerz.com/validator*' => Http::response(['APIConnect' => 'DONE'], 200)]);
    ($this->as)()->post(($this->url)('admin/gateways/sslcommerz/test'))->assertSessionHas('gateway_test.ok', true);
    Http::assertSent(fn ($r) => str_contains($r->url(), 'store_id=shop1'));

    $key = openssl_pkey_new(['private_key_bits' => 2048]);
    $public = $key === false ? 'not a key' : openssl_pkey_get_details($key)['key'];
    ($this->as)()->put(($this->url)('admin/gateways/nagad'), ['mode' => 'sandbox', 'money_account_id' => $this->account, 'values' => ['merchant_id' => 'M1', 'merchant_number' => '01711111111', 'public_key' => $public, 'private_key' => 'not a key']]);
    ($this->as)()->post(($this->url)('admin/gateways/nagad/test'))->assertSessionHas('gateway_test.ok', false);
    if ($key !== false) { // some Windows PHP builds cannot make a key without an openssl.cnf
        openssl_pkey_export($key, $private);
        ($this->as)()->put(($this->url)('admin/gateways/nagad'), ['mode' => 'sandbox', 'money_account_id' => $this->account, 'values' => ['private_key' => $private]]);
        ($this->as)()->post(($this->url)('admin/gateways/nagad/test'))->assertSessionHas('gateway_test.ok', true);
    }
});

it('gives each ISP its own secret callback address, which can be replaced', function () {
    ($this->in)(fn () => app(StepUp::class)->grant($this->owner->id));
    ($this->save)();
    $url = fn () => ($this->as)()->get(($this->url)())->viewData('page')['props']['gateways'][0]['webhook_url'];

    $first = $url();
    expect($first)->toStartWith('http')->toContain('/hooks/bkash/');
    $token = basename($first);
    $hash = fn (string $tok) => DB::connection('central')->table('gateway_webhook_routes')->where('token_hash', hash('sha256', $tok))->where('tenant_id', $this->t->id)->exists();
    expect($hash($token))->toBeTrue()->and(DB::connection('central')->table('gateway_webhook_routes')->where('token_hash', $token)->exists())->toBeFalse();

    ($this->as)()->post(($this->url)('admin/gateways/bkash/webhook'))->assertSessionHasNoErrors();
    $second = $url();
    expect($second)->not->toBe($first)->and($hash(basename($second)))->toBeTrue()->and($hash($token))->toBeFalse();
});

it('keeps the page away from staff without the right', function () {
    $low = ($this->in)(function () {
        $id = DB::connection('tenant')->table('users')->insertGetId(['name' => 'S', 'email' => 's@gw-a.test', 'password' => Hash::make('x-long-password-1')]);
        $role = DB::connection('tenant')->table('roles')->where('code', 'support')->value('id');
        DB::connection('tenant')->table('user_roles')->insert(['user_id' => $id, 'role_id' => $role]);
        DB::connection('tenant')->table('user_scopes')->insert(['user_id' => $id, 'role_id' => $role, 'scope_type' => 'all', 'scope_id' => 0]);

        return TenantUser::query()->findOrFail($id);
    });
    $this->actingAs($low)->withSession([EnsureSessionIsValid::SESSION_TENANT => $this->t->uuid])->get(($this->url)())->assertForbidden();

});

it('refuses a bad provider, mode or money account', function () {
    ($this->in)(fn () => app(StepUp::class)->grant($this->owner->id));
    ($this->as)()->put(($this->url)('admin/gateways/paypal'), ['mode' => 'sandbox', 'values' => []])->assertSessionHasErrors('user');
    ($this->save)(['money_account_id' => 9999])->assertSessionHasErrors('user');
    ($this->save)(['mode' => 'production'])->assertSessionHasErrors('mode');
});
