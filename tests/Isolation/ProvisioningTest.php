<?php

declare(strict_types=1);

use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\ProvisioningRun;
use App\Domain\Tenancy\Provisioning\TenantProvisioner;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

afterEach(function () {
    foreach (Tenant::query()->get() as $t) {
        DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$t->db_name.'`');
        DB::connection('central')->statement("DROP USER IF EXISTS '{$t->db_user}'@'%'");
    }
});

function provisionInput(): ProvisioningInput
{
    return new ProvisioningInput('Owner', 'owner@example.test', Hash::make('secret-pass-123'));
}

it('provisions a new tenant end to end within a minute', function () {
    $start = microtime(true);
    $tenant = app(TenantRegistrar::class)->register('Alpha Net', 'alpha-net', provisionInput())->refresh();

    expect(microtime(true) - $start)->toBeLessThan(60)
        ->and($tenant->status)->toBe('active')
        ->and($tenant->operating_mode)->toBe('shadow')
        ->and($tenant->schema_version)->not->toBeNull()
        ->and(ProvisioningRun::query()->where('tenant_id', $tenant->id)->where('status', 'done')->count())->toBe(5);

    $users = app(TenantContext::class)->run($tenant->toCurrent(), fn () => DB::connection('tenant')->table('users')->pluck('email')->all());
    expect($users)->toBe(['owner@example.test']);
});

it('is safe to run again after a partial run', function () {
    $tenant = app(TenantRegistrar::class)->register('Beta Net', 'beta-net', provisionInput())->refresh();
    ProvisioningRun::query()->where('tenant_id', $tenant->id)->whereIn('step', ['create_admin', 'activate'])->update(['status' => 'pending']);
    $tenant->forceFill(['status' => 'provisioning'])->save();

    app(TenantProvisioner::class)->provision($tenant, provisionInput());

    $count = app(TenantContext::class)->run($tenant->refresh()->toCurrent(), fn () => DB::connection('tenant')->table('users')->count());
    expect($count)->toBe(1)->and($tenant->status)->toBe('active');
});

it('gives each tenant a DB user that reaches only its own database', function () {
    $a = app(TenantRegistrar::class)->register('Gamma', 'gamma', provisionInput())->refresh();
    $b = app(TenantRegistrar::class)->register('Delta', 'delta', provisionInput())->refresh();

    $dsn = fn (Tenant $t, string $db) => new PDO(
        "mysql:host={$t->db_host};port={$t->db_port};dbname={$db}", $t->db_user, $t->db_password
    );

    expect($dsn($a, $a->db_name))->toBeInstanceOf(PDO::class);

    expect(fn () => $dsn($a, $b->db_name))->toThrow(PDOException::class, 'Access denied');
});

it('migrates every live tenant with tenants:migrate --sync', function () {
    $tenant = app(TenantRegistrar::class)->register('Eps', 'eps', provisionInput())->refresh();
    $tenant->forceFill(['schema_version' => null])->save();

    $this->artisan('tenants:migrate', ['--sync' => true])->assertSuccessful();

    expect($tenant->refresh()->schema_version)->not->toBeNull();
});
