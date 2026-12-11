<?php

declare(strict_types=1);

use App\Domain\Auth\TenantUser;
use App\Domain\Auth\UserAdministration;
use App\Domain\Network\NetworkDiagram;
use App\Domain\Permissions\AccessDenied;
use App\Domain\Permissions\StepUp;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

function ndIn(Tenant $t, Closure $fn): mixed
{
    return app(TenantContext::class)->run($t->toCurrent(), $fn);
}

beforeEach(function () {
    config(['cache.default' => 'database']);
    $this->t = app(TenantRegistrar::class)->register('Diagram', 'diagram-a', new ProvisioningInput('Boss', 'boss@diagram-a.test', Hash::make('correct-horse-battery')))->refresh();
    $this->owner = ndIn($this->t, fn () => (int) TenantUser::query()->where('email', 'boss@diagram-a.test')->value('id'));
    ndIn($this->t, fn () => app(StepUp::class)->grant($this->owner));
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('lays the network out as POP, routers, OLTs and the customers an offline ONU cuts off', function () {
    ndIn($this->t, function () {
        $db = DB::connection('tenant');
        $now = now();
        $branch = $db->table('branches')->insertGetId(['code' => 'B1', 'name' => 'Main', 'created_at' => $now, 'updated_at' => $now]);
        $zone = $db->table('zones')->insertGetId(['branch_id' => $branch, 'code' => 'Z1', 'name' => 'Z1', 'created_at' => $now, 'updated_at' => $now]);
        $pop = $db->table('pops')->insertGetId(['zone_id' => $zone, 'name' => 'Uttara POP', 'created_at' => $now, 'updated_at' => $now]);
        $db->table('routers')->insert([
            ['name' => 'R1', 'type' => 'mikrotik', 'host' => '10.0.0.1', 'status' => 'up', 'pop_id' => $pop, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'R-loose', 'type' => 'mikrotik', 'host' => '10.0.0.2', 'status' => 'down', 'pop_id' => null, 'created_at' => $now, 'updated_at' => $now],
        ]);
        $olt = $db->table('olts')->insertGetId(['name' => 'OLT-1', 'host' => '10.0.0.9', 'port' => 161, 'community_encrypted' => 'x', 'pop_id' => $pop,
            'oid_serial' => '1.3.6.1.4.1.9.1.1', 'oid_status' => '1.3.6.1.4.1.9.1.2', 'oid_rx' => '1.3.6.1.4.1.9.1.3', 'status' => 'up', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $cust = fn (string $code, string $name) => $db->table('customers')->insertGetId(['uuid' => (string) Str::uuid(), 'code' => $code, 'name' => $name, 'phone' => '01700000000', 'status' => 'active', 'pop_id' => $pop]);
        $c1 = $cust('C1', 'Rahim');
        $cust('C2', 'Karim');
        $item = $db->table('inventory_items')->insertGetId(['sku' => 'ONU-1', 'name' => 'ONU', 'category' => 'onu', 'unit' => 'pcs', 'serial_tracked' => true, 'created_at' => $now]);
        $db->table('inventory_serials')->insert(['item_id' => $item, 'serial' => 'AA01', 'status' => 'installed', 'customer_id' => $c1, 'created_at' => $now, 'updated_at' => $now]);
        $onu = fn (string $i, string $serial, string $status, string $signal, ?int $rx) => ['olt_id' => $olt, 'index_key' => $i, 'serial' => $serial, 'status' => $status, 'signal' => $signal, 'rx_centi_dbm' => $rx, 'created_at' => $now, 'updated_at' => $now];
        $db->table('onus')->insert([$onu('1', 'AA01', 'offline', 'none', null), $onu('2', 'AA02', 'online', 'weak', -2900), $onu('3', 'AA03', 'online', 'ok', -2000)]);

        $d = app(NetworkDiagram::class)->build($this->owner);
        expect($d['pops'])->toHaveCount(2); // the POP and "not tied to a POP"
        $p = $d['pops'][0];
        expect($p['name'])->toBe('Uttara POP')->and($p['customers'])->toBe(2)->and($p['customers_active'])->toBe(2)
            ->and($p['routers'])->toHaveCount(1)->and($p['olts'][0])->toMatchArray(['onus' => 3, 'online' => 2, 'offline' => 1, 'weak' => 1, 'customers_affected' => 1])
            ->and($p['olts'][0]['problems'])->toHaveCount(2)->and($p['olts'][0]['problems'][0]['customer'])->toBe('Rahim') // offline first, named from the inventory
            ->and($d['pops'][1]['id'])->toBeNull()->and($d['pops'][1]['routers'][0]['name'])->toBe('R-loose')
            ->and($d['totals'])->toMatchArray(['routers' => 2, 'routers_down' => 1, 'olts' => 1, 'onus' => 3, 'onus_offline' => 1, 'onus_weak' => 1, 'customers_affected' => 1])
            ->and(json_encode($d))->not->toContain('community');
    });
});

it('is for people who may see the network only', function () {
    ndIn($this->t, function () {
        $db = DB::connection('tenant');
        $mk = fn (string $role) => (int) app(UserAdministration::class)->create($this->owner, ucfirst($role), $role.'@diagram-a.test', $role, 'correct-horse-battery')['id'];
        $network = $mk('network');
        $operator = $mk('operator');
        expect(app(NetworkDiagram::class)->build($network))->toHaveKey('totals');
        expect(fn () => app(NetworkDiagram::class)->build($operator))->toThrow(AccessDenied::class);
        expect($db->table('olts')->count())->toBe(0);
    });
});
