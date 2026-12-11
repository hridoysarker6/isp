<?php

declare(strict_types=1);

use App\Domain\Auth\TenantUser;
use App\Domain\Auth\UserAdministration;
use App\Domain\Inventory\Inventory;
use App\Domain\Network\OltPoller;
use App\Domain\Network\Olts;
use App\Domain\Network\Snmp\SnmpClient;
use App\Domain\Network\Snmp\SnmpException;
use App\Domain\Network\Snmp\UdpSnmpClient;
use App\Domain\Operations\TenantTasks;
use App\Domain\Permissions\AccessDenied;
use App\Domain\Permissions\PermissionException;
use App\Domain\Permissions\StepUp;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

const OLT_SERIAL = '1.3.6.1.4.1.99.1.1';
const OLT_STATUS = '1.3.6.1.4.1.99.1.2';
const OLT_RX = '1.3.6.1.4.1.99.1.3';

/** An OLT that answers from a table we control. */
final class FakeSnmp implements SnmpClient
{
    /** @var array<string, array<string, int|string>> */
    public array $tables = [];

    public bool $down = false;

    /** @var list<string> */
    public array $communities = [];

    public function walk(string $host, int $port, string $community, string $baseOid): array
    {
        $this->communities[] = $community;
        if ($this->down) {
            throw new SnmpException('The device did not answer.');
        }

        return $this->tables[ltrim($baseOid, '.')] ?? [];
    }
}

function oltIn(Tenant $t, Closure $fn): mixed
{
    return app(TenantContext::class)->run($t->toCurrent(), $fn);
}

/** @param array<string, array{0: string, 1: int, 2: int}> $onus index => [serial, status, raw rx] */
function oltSet(FakeSnmp $f, array $onus): void
{
    $f->tables = [OLT_SERIAL => [], OLT_STATUS => [], OLT_RX => []];
    foreach ($onus as $i => [$serial, $status, $rx]) {
        $f->tables[OLT_SERIAL][$i] = $serial;
        $f->tables[OLT_STATUS][$i] = $status;
        $f->tables[OLT_RX][$i] = $rx;
    }
}

beforeEach(function () {
    config(['cache.default' => 'database']);
    app()->instance(ClockInterface::class, new MockClock('2026-12-09 04:00:00 UTC'));
    $this->snmp = new FakeSnmp;
    app()->instance(SnmpClient::class, $this->snmp);
    $this->t = app(TenantRegistrar::class)->register('OLT', 'olt-a', new ProvisioningInput('Boss', 'boss@olt-a.test', Hash::make('correct-horse-battery')))->refresh();
    $this->owner = oltIn($this->t, fn () => (int) TenantUser::query()->where('email', 'boss@olt-a.test')->value('id'));
    oltIn($this->t, fn () => app(StepUp::class)->grant($this->owner));
    $this->input = ['name' => 'OLT-1', 'vendor' => 'TestVendor', 'host' => '10.20.0.5', 'community' => 'public-secret', 'oid_serial' => OLT_SERIAL, 'oid_status' => OLT_STATUS, 'oid_rx' => OLT_RX, 'rx_divisor' => 100, 'weak_dbm' => -27];
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('reads ONUs, raises each change once, and never guesses when the OLT is silent', function () {
    oltIn($this->t, function () {
        $olts = app(Olts::class);
        $id = $olts->create($this->owner, $this->input);
        $db = DB::connection('tenant');
        $events = fn (string $n) => $db->table('domain_events')->where('name', $n)->count();

        oltSet($this->snmp, ['1.1' => ['abcd0001', 1, -2140], '1.2' => ['abcd0002', 1, -2850], '1.3' => ['abcd0003', 2, 0]]);
        $r = $olts->pollNow($this->owner, $id);
        expect($r)->toMatchArray(['onus' => 3, 'online' => 2, 'offline' => 1, 'weak' => 1])
            ->and($events('OnuWeakSignal'))->toBe(1)->and($events('OnuOffline'))->toBe(0) // first read: an offline ONU is not news
            ->and((int) $db->table('onus')->where('serial', 'ABCD0001')->value('rx_centi_dbm'))->toBe(-2140)
            ->and($db->table('onus')->where('serial', 'ABCD0003')->value('rx_centi_dbm'))->toBeNull()
            ->and($db->table('olts')->where('id', $id)->value('status'))->toBe('up');

        $olts->pollNow($this->owner, $id); // nothing changed → nothing raised
        expect($events('OnuWeakSignal'))->toBe(1);

        oltSet($this->snmp, ['1.1' => ['abcd0001', 2, 0], '1.2' => ['abcd0002', 1, -2850], '1.3' => ['abcd0003', 1, -1900]]);
        $olts->pollNow($this->owner, $id);
        expect($events('OnuOffline'))->toBe(1)->and($events('OnuRecovered'))->toBe(1)->and($events('OnuWeakSignal'))->toBe(1)
            ->and($db->table('onus')->where('serial', 'ABCD0001')->value('offline_since'))->not->toBeNull();

        $this->snmp->down = true;
        $r = $olts->pollNow($this->owner, $id);
        expect($r)->toHaveKey('error')->and($db->table('olts')->where('id', $id)->value('status'))->toBe('down')
            ->and($db->table('onus')->where('serial', 'ABCD0001')->value('status'))->toBe('offline') // unchanged
            ->and($db->table('onus')->where('serial', 'ABCD0003')->value('status'))->toBe('online')
            ->and($events('OnuOffline'))->toBe(1);
    });
});

it('treats a sentinel power value as no reading and a weak one as a flag', function () {
    oltIn($this->t, function () {
        $olts = app(Olts::class);
        $id = $olts->create($this->owner, $this->input + ['online_value' => 1]);
        oltSet($this->snmp, ['1' => ['aa01', 1, 65535], '2' => ['aa02', 1, -2700], '3' => ['aa03', 1, -2699]]);
        $olts->pollNow($this->owner, $id);
        $rows = DB::connection('tenant')->table('onus')->pluck('signal', 'serial');
        expect($rows['AA01'])->toBe('none')->and($rows['AA02'])->toBe('weak')->and($rows['AA03'])->toBe('ok');
    });
});

it('keeps the community encrypted, never lists it, and can rotate it', function () {
    oltIn($this->t, function () {
        $olts = app(Olts::class);
        $id = $olts->create($this->owner, $this->input);
        $stored = (string) DB::connection('tenant')->table('olts')->where('id', $id)->value('community_encrypted');
        expect($stored)->not->toContain('public-secret')
            ->and(json_encode($olts->list($this->owner)))->not->toContain('public-secret')->not->toContain('community');

        oltSet($this->snmp, ['1' => ['aa01', 1, -2000]]);
        $olts->pollNow($this->owner, $id);
        $olts->changeCommunity($this->owner, $id, 'new-secret');
        $olts->pollNow($this->owner, $id);
        expect($this->snmp->communities)->toContain('public-secret')->and(end($this->snmp->communities))->toBe('new-secret');
        expect($olts->setActive($this->owner, $id, false))->toBeNull()
            ->and(app(OltPoller::class)->poll($id))->toHaveKey('error'); // a stopped OLT is not read
    });
});

it('refuses addresses and OIDs that do not make sense', function () {
    oltIn($this->t, function () {
        $olts = app(Olts::class);
        foreach (['127.0.0.1', '0.0.0.0', '169.254.169.254', '224.0.0.1', 'olt.example.com', '::1', ''] as $host) {
            expect(fn () => $olts->create($this->owner, ['host' => $host] + $this->input))->toThrow(PermissionException::class);
        }
        expect(fn () => $olts->create($this->owner, ['oid_rx' => 'abc'] + $this->input))->toThrow(PermissionException::class)
            ->and(fn () => $olts->create($this->owner, ['oid_rx' => '1.3.6'] + $this->input))->toThrow(PermissionException::class)
            ->and(fn () => $olts->create($this->owner, ['community' => ''] + $this->input))->toThrow(PermissionException::class)
            ->and(fn () => $olts->create($this->owner, ['weak_dbm' => 5] + $this->input))->toThrow(PermissionException::class)
            ->and($olts->create($this->owner, ['oid_rx' => '.'.OLT_RX] + $this->input))->toBeInt()
            ->and(fn () => $olts->create($this->owner, $this->input))->toThrow(PermissionException::class); // same name twice
    });
});

it('lets the network engineer manage, support only look, and others nothing', function () {
    oltIn($this->t, function () {
        $admin = app(UserAdministration::class);
        $net = $admin->create($this->owner, 'Net', 'net@olt-a.test', 'network', 'temporary-pass-123')['id'];
        $sup = $admin->create($this->owner, 'Sup', 'sup@olt-a.test', 'support', 'temporary-pass-123')['id'];
        $op = $admin->create($this->owner, 'Op', 'op@olt-a.test', 'operator', 'temporary-pass-123')['id'];
        $olts = app(Olts::class);
        $id = $olts->create($net, $this->input);
        oltSet($this->snmp, ['1' => ['aa01', 1, -2000]]);
        $olts->pollNow($net, $id);

        expect($olts->list($sup))->toHaveCount(1)->and($olts->onus($sup))->toHaveCount(1)
            ->and(fn () => $olts->create($sup, ['name' => 'X'] + $this->input))->toThrow(AccessDenied::class)
            ->and(fn () => $olts->pollNow($sup, $id))->toThrow(AccessDenied::class)
            ->and(fn () => $olts->changeCommunity($sup, $id, 'x'))->toThrow(AccessDenied::class)
            ->and(fn () => $olts->list($op))->toThrow(AccessDenied::class)
            ->and(fn () => $olts->onus($op))->toThrow(AccessDenied::class);
    });
});

it('filters ONUs, shows the customer an installed unit belongs to, and runs on the schedule', function () {
    oltIn($this->t, function () {
        $olts = app(Olts::class);
        $id = $olts->create($this->owner, $this->input);
        $db = DB::connection('tenant');
        oltSet($this->snmp, ['1' => ['ZTEG0001', 1, -2000], '2' => ['ZTEG0002', 2, 0], '3' => ['ZTEG0003', 1, -3000]]);

        $cust = (int) $db->table('customers')->insertGetId(['uuid' => (string) str()->uuid(), 'code' => 'C9', 'name' => 'Karim', 'phone' => '01711111111', 'status' => 'active']);
        $inv = app(Inventory::class);
        $item = $inv->createItem($this->owner, 'onu-z', 'ZTE ONU', 'onu', 'pcs', true, 0);
        $inv->receive($this->owner, $item, 0, ['ZTEG0001'], null, null, null);
        $inv->install($this->owner, $item, 0, ['ZTEG0001'], $cust, null, null);

        $run = app(TenantTasks::class)->run('network.olt');
        expect($run)->toBe(['olts' => 1])
            ->and($olts->onus($this->owner, null, 'offline'))->toHaveCount(1)
            ->and($olts->onus($this->owner, null, 'weak'))->toHaveCount(1)
            ->and($olts->onus($this->owner, $id, 'all'))->toHaveCount(3)
            ->and($olts->onus($this->owner, null, 'all', 'karim'))->toHaveCount(1)
            ->and($olts->onus($this->owner, null, 'all', 'ZTEG0001')[0]['customer'])->toBe('Karim')
            ->and($olts->onus($this->owner)[0]['status'])->toBe('offline') // worst first
            ->and(in_array('network.olt', TenantTasks::PAUSED_WHEN_SUSPENDED, true))->toBeTrue();
    });
});

it('encodes a GetBulk request and decodes a reply without the snmp extension', function () {
    $tlv = fn (int $tag, string $v): string => chr($tag).chr(strlen($v)).$v;
    $int = fn (int $n): string => $tlv(0x02, $n === 0 ? "\x00" : ltrim(pack('N', $n), "\x00"));
    // 1.3.6.1.4.1.99.1.2.5 → 2B 06 01 04 01 63 01 02 05
    $oid = $tlv(0x06, "\x2B\x06\x01\x04\x01\x63\x01\x02\x05");
    $vb = fn (string $value): string => $tlv(0x30, $oid.$value);
    $reply = fn (int $reqId, int $err, string $varbinds): string => $tlv(0x30, $int(1).$tlv(0x04, 'public').$tlv(0xA2, $int($reqId).$int($err).$int(0).$tlv(0x30, $varbinds)));
    $c = new UdpSnmpClient;

    $r = $c->decodeResponse($reply(77, 0, $vb($int(1)).$vb($tlv(0x04, 'ZTEG1234')).$vb($tlv(0x04, "\x01\xFF")).$vb($tlv(0x82, '')).$vb($tlv(0x42, "\x00\x01\x00"))));
    expect($r['request_id'])->toBe(77)->and($r['error'])->toBe(0)
        ->and($r['varbinds'][0])->toBe([[1, 3, 6, 1, 4, 1, 99, 1, 2, 5], 1])
        ->and($r['varbinds'][1][1])->toBe('ZTEG1234')
        ->and($r['varbinds'][2][1])->toBe('01FF')   // binary → hex
        ->and($r['varbinds'][3][1])->toBeNull()     // end of MIB
        ->and($r['varbinds'][4][1])->toBe(256);
    expect($c->decodeResponse($reply(5, 2, ''))['error'])->toBe(2)
        ->and(fn () => $c->decodeResponse("\x30\x05\x02"))->toThrow(SnmpException::class)
        ->and(fn () => $c->decodeResponse('garbage'))->toThrow(SnmpException::class);

    $req = $c->bulkRequest('public', 300, [1, 3, 6, 1, 4, 1, 99, 1, 2]);
    expect($req[0])->toBe("\x30")->and($req)->toContain("\x04\x06public")->toContain("\xA5")
        ->and($req)->toContain("\x06\x08\x2B\x06\x01\x04\x01\x63\x01\x02") // the OID, packed
        ->and($req)->toContain("\x02\x02\x01\x2C"); // request id 300
});
