<?php

declare(strict_types=1);

use App\Domain\Settings\InvalidSetting;
use App\Domain\Settings\ScopeContext;
use App\Domain\Settings\ScopeType as S;
use App\Domain\Settings\SettingsPortability;
use App\Domain\Settings\SettingsPresets;
use App\Domain\Settings\SettingsResolver;
use App\Domain\Settings\SettingsService;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

beforeEach(function () {
    config(['cache.default' => 'database']);
    $this->clock = new MockClock('2026-12-05 08:00:00 UTC');
    app()->instance(ClockInterface::class, $this->clock);
    app()->forgetInstance(SettingsResolver::class);
    app()->forgetInstance(SettingsService::class);

    $this->tenant = app(TenantRegistrar::class)->register('Set Co', 'set-co', new ProvisioningInput('O', 'o@example.test', Hash::make('x-secret-123')))->refresh();
    app(TenantContext::class)->switchTo($this->tenant->toCurrent());
    $this->settings = app(SettingsService::class);
    $this->resolver = app(SettingsResolver::class);
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->tenant->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->tenant->db_user}'@'%'");
});

function d(string $date): CarbonImmutable
{
    return CarbonImmutable::parse($date, 'Asia/Dhaka');
}

it('returns the platform default when nothing is set', function () {
    expect($this->resolver->int('suspend.grace_days'))->toBe(2)
        ->and($this->resolver->string('billing.type'))->toBe('prepaid_invoice');
});

it('lets the most specific scope win', function () {
    $this->settings->set('suspend.grace_days', S::Tenant, 0, 3);
    $this->settings->set('suspend.grace_days', S::Package, 10, 5);
    $this->settings->set('suspend.grace_days', S::Reseller, 4, 7);
    $this->settings->set('suspend.grace_days', S::Customer, 99, 9);

    $ctx = ScopeContext::tenant()->with(S::Package, 10)->with(S::Reseller, 4)->with(S::Customer, 99)->with(S::Connection, 1);

    expect($this->resolver->int('suspend.grace_days'))->toBe(3)
        ->and($this->resolver->int('suspend.grace_days', ScopeContext::tenant()->with(S::Package, 10)))->toBe(5)
        ->and($this->resolver->int('suspend.grace_days', ScopeContext::tenant()->with(S::Package, 10)->with(S::Reseller, 4)))->toBe(5) // package beats reseller
        ->and($this->resolver->int('suspend.grace_days', ScopeContext::tenant()->with(S::Reseller, 4)))->toBe(7)
        ->and($this->resolver->int('suspend.grace_days', $ctx))->toBe(9)
        ->and($this->resolver->int('suspend.grace_days', ScopeContext::tenant()->with(S::Customer, 12345)))->toBe(3);
});

it('keeps history: a future change does not affect today or the past', function () {
    $this->settings->set('suspend.grace_days', S::Tenant, 0, 3, d('2026-12-05'));
    $this->settings->set('suspend.grace_days', S::Tenant, 0, 10, d('2027-01-01'));

    expect($this->resolver->int('suspend.grace_days'))->toBe(3)
        ->and($this->resolver->int('suspend.grace_days', null, d('2026-12-31')))->toBe(3)
        ->and($this->resolver->int('suspend.grace_days', null, d('2027-01-01')))->toBe(10)
        ->and($this->resolver->int('suspend.grace_days', null, d('2026-11-01')))->toBe(2) // before any value: default
        ->and($this->settings->preview('suspend.grace_days', ScopeContext::tenant(), d('2027-02-01')))->toBe(10);

    $this->clock->modify('+30 days'); // now 2027-01-04 in Dhaka
    expect($this->resolver->int('suspend.grace_days'))->toBe(10);
});

it('uses the Dhaka date, not the UTC date', function () {
    $this->clock->modify('2026-12-05 19:00:00 UTC'); // already 2026-12-06 01:00 in Dhaka
    $this->settings->set('suspend.grace_days', S::Tenant, 0, 4, d('2026-12-06'));

    expect($this->resolver->int('suspend.grace_days'))->toBe(4);
});

it('refuses past effective dates unless backdating is allowed', function () {
    expect(fn () => $this->settings->set('suspend.grace_days', S::Tenant, 0, 3, d('2026-12-01')))->toThrow(InvalidSetting::class, 'in the past');
    $this->settings->set('suspend.grace_days', S::Tenant, 0, 3, d('2026-12-01'), allowBackdate: true);
    expect($this->resolver->int('suspend.grace_days'))->toBe(3);
});

it('validates type, range, enum values and allowed scopes', function () {
    $set = fn (string $k, S $s, mixed $v) => $this->settings->set($k, $s, $s === S::Tenant ? 0 : 1, $v);

    expect(fn () => $set('suspend.grace_days', S::Tenant, '3'))->toThrow(InvalidSetting::class)
        ->and(fn () => $set('suspend.grace_days', S::Tenant, 999))->toThrow(InvalidSetting::class)
        ->and(fn () => $set('billing.type', S::Tenant, 'monthly'))->toThrow(InvalidSetting::class)
        ->and(fn () => $set('billing.type', S::Customer, 'postpaid'))->toThrow(InvalidSetting::class, 'cannot be set at scope')
        ->and(fn () => $set('nope.key', S::Tenant, 1))->toThrow(InvalidArgumentException::class, 'Unknown setting')
        ->and(fn () => $this->settings->set('suspend.grace_days', S::Tenant, 5, 3))->toThrow(InvalidSetting::class, 'scope id 0');
});

it('replaces a value set twice for the same date and serves it fresh from cache', function () {
    $this->settings->set('suspend.grace_days', S::Tenant, 0, 3);
    expect($this->resolver->int('suspend.grace_days'))->toBe(3); // primes cache

    $this->settings->set('suspend.grace_days', S::Tenant, 0, 6);

    expect($this->resolver->int('suspend.grace_days'))->toBe(6)
        ->and(DB::connection('tenant')->table('setting_values')->count())->toBe(1);
});

it('publishes SettingChanged for the audit trail', function () {
    $this->settings->set('suspend.grace_days', S::Tenant, 0, 3, null, 5);

    $e = DB::connection('tenant')->table('domain_events')->where('name', 'SettingChanged')->first();
    $payload = json_decode($e->payload, true);

    expect($payload['key'])->toBe('suspend.grace_days')->and($payload['value'])->toBe(['v' => 3])->and($payload['changed_by'])->toBe(5);
});

it('exports and re-imports configuration, all or nothing', function () {
    $this->settings->set('suspend.grace_days', S::Tenant, 0, 4);
    $this->settings->set('billing.type', S::Package, 7, 'recharge');
    $export = app(SettingsPortability::class)->export();

    DB::connection('tenant')->table('setting_values')->delete();
    $this->resolver->forget('suspend.grace_days');
    $this->resolver->forget('billing.type');

    expect(app(SettingsPortability::class)->import($export))->toBe(2)
        ->and($this->resolver->int('suspend.grace_days'))->toBe(4)
        ->and($this->resolver->string('billing.type', ScopeContext::tenant()->with(S::Package, 7)))->toBe('recharge');

    $bad = ['settings' => [
        ['key' => 'suspend.grace_days', 'scope_type' => 'tenant', 'scope_id' => 0, 'value' => 8, 'effective_from' => '2026-12-05'],
        ['key' => 'billing.type', 'scope_type' => 'tenant', 'scope_id' => 0, 'value' => 'nonsense', 'effective_from' => '2026-12-05'],
    ]];
    expect(fn () => app(SettingsPortability::class)->import($bad))->toThrow(InvalidSetting::class)
        ->and($this->resolver->int('suspend.grace_days'))->toBe(4);
});

it('applies an onboarding preset', function () {
    app(SettingsPresets::class)->apply('postpaid_cycle');

    expect($this->resolver->string('billing.type'))->toBe('postpaid')
        ->and($this->resolver->string('billing.cycle'))->toBe('anniversary');
    expect(fn () => app(SettingsPresets::class)->apply('missing'))->toThrow(InvalidArgumentException::class);
});

it('keeps settings separate between tenants', function () {
    $this->settings->set('suspend.grace_days', S::Tenant, 0, 9);

    $other = app(TenantRegistrar::class)->register('Other Co', 'other-co', new ProvisioningInput('O', 'p@example.test', Hash::make('x-secret-123')))->refresh();
    app(TenantContext::class)->run($other->toCurrent(), function () {
        expect(app(SettingsResolver::class)->int('suspend.grace_days'))->toBe(2);
    });
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$other->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$other->db_user}'@'%'");

    expect($this->resolver->int('suspend.grace_days'))->toBe(9);
});
