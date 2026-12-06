<?php

declare(strict_types=1);

use App\Domain\Encryption\Casts\TenantEncrypted;
use App\Domain\Encryption\DataKeyService;
use App\Domain\Encryption\EncryptionException;
use App\Domain\Encryption\KeyRotator;
use App\Domain\Encryption\MasterKeys;
use App\Domain\Encryption\ReencryptTenantJob;
use App\Domain\Encryption\TenantCipher;
use App\Domain\Settings\ScopeType as S;
use App\Domain\Settings\SettingDefinition;
use App\Domain\Settings\SettingsCatalog;
use App\Domain\Settings\SettingsResolver;
use App\Domain\Settings\SettingsService;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\NoTenantContext;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

function newTenant(string $slug): Tenant
{
    return app(TenantRegistrar::class)->register(strtoupper($slug), $slug, new ProvisioningInput('O', $slug.'@example.test', Hash::make('x-secret-123')))->refresh();
}

function dropTenant(Tenant $t): void
{
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$t->db_user}'@'%'");
}

beforeEach(function () {
    config(['cache.default' => 'database']);
    $this->tenant = newTenant('enc-a');
    $this->other = newTenant('enc-b');
    $this->ctx = app(TenantContext::class);
    $this->ctx->switchTo($this->tenant->toCurrent());
    $this->cipher = app(TenantCipher::class);
    $this->keys = app(DataKeyService::class);
    app(SettingsCatalog::class)->register(new SettingDefinition('test.secret', 'string', '', [S::Tenant], sensitive: true));
});

afterEach(function () {
    $this->ctx->switchTo(null);
    dropTenant($this->tenant);
    dropTenant($this->other);
});

it('creates a wrapped version-1 data key for each new tenant', function () {
    $row = DB::connection('central')->table('tenant_data_keys')->where('tenant_id', $this->tenant->id)->first();
    expect($row->version)->toBe(1)->and($row->status)->toBe('active')
        ->and($row->key_wrapped)->not->toContain($this->keys->key($this->tenant->id, 1))
        ->and(base64_encode($this->keys->key($this->tenant->id, 1)))->not->toBe($row->key_wrapped)
        ->and($this->tenant->active_data_key_version)->toBe(1);
    // different tenants, different keys
    expect($this->keys->key($this->tenant->id, 1))->not->toBe($this->keys->key($this->other->id, 1));
});

it('round-trips and carries the key version in the ciphertext', function () {
    $c = $this->cipher->encrypt('router-pass');
    expect($c)->toStartWith('tk:1:')->not->toContain('router-pass')
        ->and($this->cipher->decrypt($c))->toBe('router-pass')
        ->and($this->cipher->encrypt('router-pass'))->not->toBe($c); // fresh IV
});

it('fails closed without a tenant context and rejects tampering and foreign ciphertext', function () {
    $c = $this->cipher->encrypt('secret');
    expect(fn () => $this->cipher->decrypt(substr($c, 0, -3).'AAA'))->toThrow(DecryptException::class);

    $this->ctx->switchTo($this->other->toCurrent());
    expect(fn () => $this->cipher->decrypt($c))->toThrow(DecryptException::class);

    $this->ctx->switchTo(null);
    expect(fn () => $this->cipher->encrypt('x'))->toThrow(NoTenantContext::class);
    expect(fn () => $this->cipher->decrypt('plain-text'))->toThrow(NoTenantContext::class);
    $this->ctx->switchTo($this->tenant->toCurrent());
    expect(fn () => $this->cipher->decrypt('plain-text'))->toThrow(EncryptionException::class);
});

it('stores sensitive settings under the tenant key', function () {
    app(SettingsService::class)->set('test.secret', S::Tenant, 0, 'gateway-key-123');
    $raw = (string) DB::connection('tenant')->table('setting_values')->where('key', 'test.secret')->value('value');
    expect($raw)->toStartWith('tk:1:')->not->toContain('gateway-key-123')
        ->and(app(SettingsResolver::class)->string('test.secret'))->toBe('gateway-key-123');
});

it('has a cast for tenant columns', function () {
    $cast = new TenantEncrypted;
    $model = new class extends Model {};
    $stored = $cast->set($model, 'secret', 'nid-1234', []);
    expect($stored)->toStartWith('tk:1:')
        ->and($cast->get($model, 'secret', $stored, []))->toBe('nid-1234')
        ->and($cast->set($model, 'secret', null, []))->toBeNull();
});

it('keeps central secrets on the platform key, also inside a tenant context', function () {
    $raw = (string) DB::connection('central')->table('tenants')->where('id', $this->tenant->id)->value('db_password');
    expect($raw)->not->toStartWith('tk:')
        ->and(Tenant::query()->find($this->tenant->id)->db_password)->toBe($this->tenant->db_password);
});

it('rotates the key, re-encrypts in the background and retires the old version', function () {
    $svc = app(SettingsService::class);
    $svc->set('test.secret', S::Tenant, 0, 'before-rotation');
    $old = $this->cipher->encrypt('old-value');

    $this->artisan('tenants:rotate-key', ['slug' => 'enc-a'])->assertSuccessful();

    // queue is sync in tests, so the job already finished
    $raw = (string) DB::connection('tenant')->table('setting_values')->where('key', 'test.secret')->value('value');
    expect($raw)->toStartWith('tk:2:')
        ->and(app(SettingsResolver::class)->string('test.secret'))->toBe('before-rotation')
        ->and($this->cipher->encrypt('new'))->toStartWith('tk:2:')
        ->and($this->cipher->decrypt($old))->toBe('old-value') // old ciphertext elsewhere still opens
        ->and(DB::connection('central')->table('tenant_data_keys')->where('tenant_id', $this->tenant->id)->orderBy('version')->pluck('status')->all())
        ->toBe(['retired', 'active'])
        ->and($this->tenant->refresh()->active_data_key_version)->toBe(2);
});

it('keeps the old key in "retiring" while data still uses it', function () {
    app(SettingsService::class)->set('test.secret', S::Tenant, 0, 'v');
    $this->keys->rotate($this->tenant);
    expect(app(KeyRotator::class)->retireDrained())->toBe([])
        ->and($this->keys->retiringVersions($this->tenant->id))->toBe([1]);

    ReencryptTenantJob::dispatchSync();
    expect($this->keys->retiringVersions($this->tenant->id))->toBe([]);
    expect(fn () => $this->keys->retire($this->tenant->id, 2))->toThrow(EncryptionException::class);
});

it('re-wraps data keys after a master key change without touching data', function () {
    $c = $this->cipher->encrypt('keep me');
    $a = random_bytes(32);
    $b = random_bytes(32);
    app()->instance(MasterKeys::class, new MasterKeys(['a' => $a], 'a'));
    app()->forgetInstance(DataKeyService::class);
    app()->forgetInstance(TenantCipher::class);
    // existing keys were wrapped by the dev key, so wrap fresh ones under "a" to simulate the old master
    $first = app(DataKeyService::class);
    DB::connection('central')->table('tenant_data_keys')->delete();
    $first->provision($this->tenant->refresh());
    $c = app(TenantCipher::class)->encrypt('keep me');

    app()->instance(MasterKeys::class, new MasterKeys(['a' => $a, 'b' => $b], 'b'));
    app()->forgetInstance(DataKeyService::class);
    app()->forgetInstance(TenantCipher::class);
    expect(app(DataKeyService::class)->rewrapAll())->toBe(1)
        ->and(DB::connection('central')->table('tenant_data_keys')->value('master_key_id'))->toBe('b');

    // only master key b is needed now
    app()->instance(MasterKeys::class, new MasterKeys(['b' => $b], 'b'));
    app()->forgetInstance(DataKeyService::class);
    app()->forgetInstance(TenantCipher::class);
    expect(app(TenantCipher::class)->decrypt($c))->toBe('keep me');
});

it('refuses a wrongly sized or missing master key', function () {
    expect(fn () => new MasterKeys(['a' => 'short'], 'a'))->toThrow(EncryptionException::class)
        ->and(fn () => new MasterKeys(['a' => random_bytes(32)], 'zzz'))->toThrow(EncryptionException::class);
});

it('makes data unreadable once the tenant keys are shredded', function () {
    $c = $this->cipher->encrypt('gone soon');
    $this->keys->shred($this->tenant);
    app()->forgetInstance(DataKeyService::class);
    app()->forgetInstance(TenantCipher::class);
    expect(fn () => app(TenantCipher::class)->decrypt($c))->toThrow(EncryptionException::class);
    // the other tenant is unaffected
    $this->ctx->switchTo($this->other->toCurrent());
    expect(app(TenantCipher::class)->decrypt(app(TenantCipher::class)->encrypt('fine')))->toBe('fine');
});
