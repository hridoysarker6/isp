<?php

declare(strict_types=1);

use App\Domain\Platform\LifecycleException;
use App\Domain\Platform\PlatformUser;
use App\Domain\Platform\TenantLifecycle;
use App\Domain\Platform\TenantPurge;
use App\Domain\Saas\SaasPlan;
use App\Domain\Saas\SaasSubscription;
use App\Domain\Saas\SubscriptionService;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

beforeEach(function () {
    config(['cache.default' => 'database', 'tenancy.central_host' => 'admin.isp.test', 'tenancy.retention_days' => 365]);
    app()->instance(ClockInterface::class, new MockClock('2026-12-15 08:00:00 UTC'));
    $this->t = app(TenantRegistrar::class)->register('PG', 'pg-a', new ProvisioningInput('Boss', 'boss@pg-a.test', Hash::make('correct-horse-battery')))->refresh();
    $mk = fn (string $role) => PlatformUser::query()->create(['name' => ucfirst($role), 'email' => "{$role}@pg.test", 'role' => $role, 'password' => 'platform-pass-12345', 'status' => 'active']);
    $this->owner = $mk('owner');
    $this->support = $mk('support');
    $this->code = 'pg-'.uniqid();
    $this->plan = SaasPlan::query()->create(['code' => $this->code, 'name' => 'M', 'price_minor' => 150000, 'billing_period' => 'monthly']);
    app(SubscriptionService::class)->start($this->t, $this->plan);
    $this->c = fn (string $p = '') => 'http://admin.isp.test/'.ltrim($p, '/');
    $this->dbExists = fn () => DB::connection('central')->table('information_schema.SCHEMATA')->where('SCHEMA_NAME', $this->t->db_name)->exists();
    $this->userExists = fn () => DB::connection('central')->table('mysql.user')->where('User', $this->t->db_user)->exists();
    // the ISP is closed, this many days ago
    $this->close = function (int $daysAgo) {
        $life = app(TenantLifecycle::class);
        $life->suspend($this->owner->id, $this->t->id, 'Unpaid');
        $life->terminate($this->owner->id, $this->t->id, 'Gone', 'pg-a');
        Tenant::query()->whereKey($this->t->id)->update(['terminated_at' => '2026-12-15 00:00:00']);
        Tenant::query()->whereKey($this->t->id)->update(['terminated_at' => now()->setDate(2026, 12, 15)->subDays($daysAgo)->format('Y-m-d').' 00:00:00']);
    };
    $this->tenantDir = storage_path('app/tenants/'.$this->t->uuid);
    $this->backupDir = storage_path('app/backups/'.$this->t->slug);
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    File::deleteDirectory($this->tenantDir);
    File::deleteDirectory($this->backupDir);
    DB::connection('central')->table('platform_audit_logs')->delete();
    DB::connection('central')->table('saas_payments')->where('tenant_id', $this->t->id)->delete();
    SaasSubscription::query()->where('tenant_id', $this->t->id)->delete();
    SaasPlan::query()->where('code', $this->code)->delete();
    PlatformUser::query()->where('email', 'like', '%@pg.test')->delete();
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('keeps the data until the retention period is over, whatever is typed', function () {
    ($this->close)(100);
    $purge = app(TenantPurge::class);
    expect($purge->isDue($this->t->refresh()))->toBeFalse()->and($purge->eligibleOn($this->t)->toDateString())->toBe('2027-09-06');
    expect(fn () => $purge->purge($this->owner->id, $this->t->id, 'pg-a'))->toThrow(LifecycleException::class, 'kept until 2027-09-06');
    expect(($this->dbExists)())->toBeTrue()->and($purge->due())->toBe([]);
});

it('never lets the retention fall below a year, even if configured lower', function () {
    config(['tenancy.retention_days' => 7]);
    ($this->close)(30);
    expect(app(TenantPurge::class)->retentionDays())->toBe(365)->and(app(TenantPurge::class)->isDue($this->t->refresh()))->toBeFalse();
});

it('refuses a running ISP, a wrong name, and does nothing in those cases', function () {
    $purge = app(TenantPurge::class);
    expect(fn () => $purge->purge($this->owner->id, $this->t->id, 'pg-a'))->toThrow(LifecycleException::class, 'closed account');
    ($this->close)(400);
    expect(fn () => $purge->purge($this->owner->id, $this->t->id, 'pg-b'))->toThrow(LifecycleException::class, 'short name')
        ->and(fn () => $purge->purge($this->owner->id, 999999, 'pg-a'))->toThrow(LifecycleException::class, 'Unknown');
    expect(($this->dbExists)())->toBeTrue()->and(($this->userExists)())->toBeTrue();
});

it('destroys the database, its user, keys, domains and files once due, and keeps our own records', function () {
    ($this->close)(400);
    File::ensureDirectoryExists($this->tenantDir);
    File::put($this->tenantDir.'/receipt.pdf', 'x');
    File::ensureDirectoryExists($this->backupDir);
    File::put($this->backupDir.'/pg-a.sql.gz', 'x');
    $other = Tenant::query()->where('id', '!=', $this->t->id)->where('status', '!=', 'terminated')->first();
    $otherDirs = $other === null ? null : storage_path('app/tenants/'.$other->uuid);
    $purge = app(TenantPurge::class);
    expect($purge->due())->toHaveCount(1)->and(($this->dbExists)())->toBeTrue()->and(($this->userExists)())->toBeTrue();

    $purge->purge($this->owner->id, $this->t->id, ' pg-a ', '10.0.0.1');

    expect(($this->dbExists)())->toBeFalse()->and(($this->userExists)())->toBeFalse()
        ->and(DB::connection('central')->table('tenant_data_keys')->where('tenant_id', $this->t->id)->count())->toBe(0)
        ->and(DB::connection('central')->table('tenant_domains')->where('tenant_id', $this->t->id)->count())->toBe(0)
        ->and(is_dir($this->tenantDir))->toBeFalse()->and(is_dir($this->backupDir))->toBeFalse();
    $row = DB::connection('central')->table('tenants')->where('id', $this->t->id)->first();
    expect($row->status)->toBe('terminated')->and($row->purged_at)->not->toBeNull()->and((int) $row->purged_by)->toBe($this->owner->id);
    expect(SaasSubscription::query()->where('tenant_id', $this->t->id)->exists())->toBeTrue();
    expect(DB::connection('central')->table('platform_audit_logs')->where('action', 'tenant.purged')->where('tenant_id', $this->t->id)->count())->toBe(1);
    expect($purge->due())->toBe([])->and(fn () => $purge->purge($this->owner->id, $this->t->id, 'pg-a'))->toThrow(LifecycleException::class, 'already deleted');
    if ($otherDirs !== null) {
        expect(DB::connection('central')->table('tenants')->where('id', $other->id)->value('status'))->toBe($other->status);
    }
});

it('refuses names that are not what provisioning generates, so a bad row can never drop another database', function () {
    ($this->close)(400);
    DB::connection('central')->table('tenants')->where('id', $this->t->id)->update(['db_name' => 'isp_central; x']);
    expect(fn () => app(TenantPurge::class)->purge($this->owner->id, $this->t->id, 'pg-a'))->toThrow(LifecycleException::class, 'names look wrong');
    expect(DB::connection('central')->table('tenants')->where('id', $this->t->id)->value('purged_at'))->toBeNull();
    DB::connection('central')->table('tenants')->where('id', $this->t->id)->update(['db_name' => $this->t->db_name]);
    expect(($this->dbExists)())->toBeTrue();
});

it('is for the platform owner only, through the page too', function () {
    ($this->close)(400);
    $this->actingAs($this->support, 'platform')->post(($this->c)("tenants/{$this->t->id}/purge"), ['confirm_slug' => 'pg-a'])->assertForbidden();
    expect(($this->dbExists)())->toBeTrue();

    $this->actingAs($this->owner, 'platform')->get(($this->c)("tenants/{$this->t->id}"))->assertInertia(fn ($p) => $p->where('retention.due', true)->where('retention.purged_at', null));
    $this->actingAs($this->owner, 'platform')->post(($this->c)("tenants/{$this->t->id}/purge"), ['confirm_slug' => 'nope'])->assertSessionHasErrors('lifecycle');
    expect(($this->dbExists)())->toBeTrue();
    $this->actingAs($this->owner, 'platform')->post(($this->c)("tenants/{$this->t->id}/purge"), ['confirm_slug' => 'pg-a'])->assertSessionHasNoErrors();
    expect(($this->dbExists)())->toBeFalse();
    $this->actingAs($this->owner, 'platform')->get(($this->c)("tenants/{$this->t->id}"))->assertInertia(fn ($p) => $p->where('retention.purged_at', fn ($v) => $v !== null));
});

it('only lists due accounts and never deletes from the command', function () {
    ($this->close)(400);
    $this->artisan('tenants:purge-due')->expectsOutputToContain('pg-a')->assertSuccessful();
    expect(($this->dbExists)())->toBeTrue();
});
