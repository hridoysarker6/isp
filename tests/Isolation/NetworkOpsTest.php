<?php

declare(strict_types=1);

use App\Domain\Auth\Http\EnsureSessionIsValid;
use App\Domain\Auth\TenantUser;
use App\Domain\Core\Customers;
use App\Domain\Core\Packages;
use App\Domain\Network\Discovery;
use App\Domain\Network\Drivers\FakeDriver;
use App\Domain\Network\IpLog;
use App\Domain\Network\NetworkCommands;
use App\Domain\Network\NetworkDriver;
use App\Domain\Network\NetworkSync;
use App\Domain\Network\Reconciler;
use App\Domain\Network\Routers;
use App\Domain\Network\RouterTunnels;
use App\Domain\Network\SessionMonitor;
use App\Domain\Network\Snapshots;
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

function nopIn(Tenant $t, Closure $fn): mixed
{
    return app(TenantContext::class)->run($t->toCurrent(), $fn);
}

/** Router that this system owns, so commands really run. */
function nopOwn(object $test): void
{
    $r = app(Routers::class);
    $r->setMode($test->owner->id, $test->rid, 'normal');
    $r->testConnection($test->owner->id, $test->rid);
    $r->setWriteOwner($test->owner->id, $test->rid, 'new');
}

beforeEach(function () {
    config(['cache.default' => 'database']);
    $this->clock = new MockClock('2026-12-08 08:00:00 UTC');
    app()->instance(ClockInterface::class, $this->clock);
    $this->fake = new FakeDriver;
    app()->instance(NetworkDriver::class, $this->fake);
    $this->t = app(TenantRegistrar::class)->register('NO', 'no-a', new ProvisioningInput('Boss', 'boss@no-a.test', Hash::make('correct-horse-battery')))->refresh();
    $this->owner = nopIn($this->t, fn () => TenantUser::query()->where('email', 'boss@no-a.test')->firstOrFail());
    $this->session = [EnsureSessionIsValid::SESSION_TENANT => $this->t->uuid];
    nopIn($this->t, function () {
        $this->rid = app(Routers::class)->create($this->owner->id, ['name' => 'core-1', 'host' => '10.200.0.9', 'api_user' => 'isp-api', 'api_password' => 'pw']);
        app(Packages::class)->create($this->owner->id, 'HOME5', 'Home 5', 'pppoe', 5_000, 2_000, 40_000);
        $made = app(Customers::class)->create($this->owner->id, ['name' => 'Karim', 'phone' => '01712345678']);
        $pkg = (int) DB::connection('tenant')->table('packages')->value('id');
        $this->cid = $made['id'];
        $this->conn = app(Customers::class)->addConnection($this->owner->id, $made['id'], $pkg, 'karim01', 'topsecret')['id'];
        DB::connection('tenant')->table('connections')->where('id', $this->conn)->update(['status' => 'active']);
        app(NetworkSync::class)->assignRouter($this->owner->id, $this->conn, $this->rid);
    });
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->table('router_tunnels')->where('tenant_id', $this->t->id)->delete();
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('queues profiles and secrets, keeps passwords encrypted in the queue, and delivers them once owned', function () {
    nopIn($this->t, function () {
        $sync = app(NetworkSync::class);
        expect($sync->syncProfiles($this->owner->id, $this->rid, 'pppoe-pool'))->toBe(2)->and($sync->syncSecrets($this->owner->id, $this->rid))->toBe(1);
        expect($sync->syncSecrets($this->owner->id, $this->rid))->toBe(1); // asked twice, still one command
        expect(DB::connection('tenant')->table('network_commands')->count())->toBe(3);
        expect(DB::connection('tenant')->table('network_commands')->where('command', 'create_secret')->value('payload'))->not->toContain('topsecret');

        nopOwn($this);
        app(NetworkCommands::class)->runDue();
        expect($this->fake->profiles[$this->rid]['pkg-home5']['rate_limit'])->toBe('2000k/5000k')
            ->and($this->fake->secrets[$this->rid]['karim01'])->toMatchArray(['profile' => 'pkg-home5', 'password' => 'topsecret']);
    });
});

it('tracks sessions, writes the history, and does not guess when the router is unreachable', function () {
    nopIn($this->t, function () {
        $m = app(SessionMonitor::class);
        $this->fake->sessions = [['session_id' => '*1', 'username' => 'karim01', 'ip' => '100.64.1.5', 'mac' => 'AA:BB:CC:DD:EE:FF', 'uptime_sec' => 600]];
        expect($m->poll($this->rid))->toBe(['started' => 1, 'ended' => 0, 'online' => 1]);
        expect($m->poll($this->rid))->toBe(['started' => 0, 'ended' => 0, 'online' => 1]);
        expect($m->online($this->owner->id)[0])->toMatchArray(['username' => 'karim01', 'customer' => 'Karim']);

        $this->fake->takeDown($this->rid);
        expect($m->poll($this->rid))->toHaveKey('error');
        expect(DB::connection('tenant')->table('online_sessions')->count())->toBe(1); // still shown, not cleared

        $this->fake->takeDown($this->rid, false);
        $this->fake->sessions = [];
        $this->clock->modify('+10 minutes');
        expect($m->poll($this->rid))->toMatchArray(['ended' => 1, 'online' => 0]);
        expect(DB::connection('tenant')->table('session_history')->first())->toMatchArray(['username' => 'karim01', 'terminate_cause' => 'not-seen']);
        expect(DB::connection('tenant')->table('usage_daily')->first())->toMatchArray(['sessions' => 1, 'online_seconds' => 600]);
    });
});

it('scans a router read-only and lists names that differ', function () {
    nopIn($this->t, function () {
        $this->fake->secrets[$this->rid] = ['stranger' => ['name' => 'stranger', 'profile' => 'default', 'disabled' => false, 'password' => null]];
        $this->fake->profiles[$this->rid] = ['default' => ['name' => 'default', 'rate_limit' => null, 'pool' => null]];
        $r = app(Discovery::class)->scan($this->owner->id, $this->rid);
        expect($r)->toMatchArray(['secrets' => 1, 'matched' => 0, 'unknown' => ['stranger'], 'missing' => ['karim01'], 'profiles' => 1]);
        expect($this->fake->executed)->toBe([]);
    });
});

it('only reports on a legacy router, fixes drift on an owned one, never deletes, and closes what healed', function () {
    nopIn($this->t, function () {
        $rec = app(Reconciler::class);
        $this->fake->secrets[$this->rid] = ['stranger' => ['name' => 'stranger', 'profile' => 'default', 'disabled' => false, 'password' => null]];
        expect($rec->run($this->rid))->toBe(['open' => 2, 'fixed' => 0]);
        expect($rec->run($this->rid))->toBe(['open' => 2, 'fixed' => 0]);
        expect(DB::connection('tenant')->table('reconcile_findings')->count())->toBe(2); // not duplicated
        expect(DB::connection('tenant')->table('reconcile_findings')->pluck('action')->unique()->all())->toBe(['alerted']);

        nopOwn($this);
        expect($rec->run($this->rid)['fixed'])->toBe(1);
        app(NetworkCommands::class)->runDue();
        expect($this->fake->secrets[$this->rid])->toHaveKeys(['karim01', 'stranger']); // stranger untouched
        expect($rec->run($this->rid))->toBe(['open' => 1, 'fixed' => 0]);
        expect(DB::connection('tenant')->table('reconcile_findings')->where('kind', 'missing_secret')->whereNull('resolved_at')->count())->toBe(0);

        $id = (int) DB::connection('tenant')->table('reconcile_findings')->where('kind', 'unknown_secret')->value('id');
        $rec->adopt($this->owner->id, $id);
        expect($rec->findings($this->owner->id))->toBe([]);
    });
});

it('snapshots a router with passwords encrypted and rolls back only by adding and restoring', function () {
    nopIn($this->t, function () {
        $this->fake->secrets[$this->rid] = [
            'a' => ['name' => 'a', 'profile' => 'gold', 'disabled' => false, 'password' => 'pa'],
            'b' => ['name' => 'b', 'profile' => 'gold', 'disabled' => true, 'password' => 'pb'],
        ];
        $snaps = app(Snapshots::class);
        $id = $snaps->take($this->owner->id, $this->rid, 'pre_cutover');
        expect(DB::connection('tenant')->table('router_snapshots')->value('content'))->toStartWith('tk:');

        unset($this->fake->secrets[$this->rid]['a']);
        $this->fake->secrets[$this->rid]['b']['disabled'] = false;
        $this->fake->secrets[$this->rid]['c'] = ['name' => 'c', 'profile' => 'x', 'disabled' => false, 'password' => null];
        nopOwn($this);
        expect($snaps->rollback($this->owner->id, $this->rid, $id))->toBe(2); // create a, disable b
        app(NetworkCommands::class)->runDue();
        expect($this->fake->secrets[$this->rid])->toHaveKeys(['a', 'b', 'c'])->and($this->fake->secrets[$this->rid]['b']['disabled'])->toBeTrue()
            ->and($this->fake->secrets[$this->rid]['a']['password'])->toBe('pa');
    });
});

it('gives each router its own tunnel address, rotates keys, and holds commands while the tunnel is down', function () {
    nopIn($this->t, function () {
        $tun = app(RouterTunnels::class);
        $a = $tun->provision($this->owner->id, $this->rid);
        expect($a['tunnel_ip'])->toStartWith('10.200.')->and($a['script'])->toContain('wireguard')->toContain('isp-saas-api');
        expect(DB::connection('central')->table('router_tunnels')->where('tenant_id', $this->t->id)->first()->peer_public_key)->not->toBeNull();
        $again = $tun->provision($this->owner->id, $this->rid);
        expect($again['tunnel_ip'])->toBe($a['tunnel_ip'])->and($again['script'])->not->toBe($a['script']);
        expect(DB::connection('tenant')->table('routers')->value('host'))->toBe($a['tunnel_ip']);

        $tun->recordHandshake($a['tunnel_ip']);
        expect($tun->health($this->owner->id, $this->rid)['status'])->toBe('up');
        $this->clock->modify('+10 minutes');
        expect($tun->markStale())->toBeGreaterThanOrEqual(1);
        expect($tun->health($this->owner->id, $this->rid)['status'])->toBe('down');

        nopOwn($this);
        app(NetworkCommands::class)->enqueue($this->rid, 'disable_secret', ['username' => 'karim01'], 'k1');
        expect(app(NetworkCommands::class)->runDue())->toMatchArray(['waiting' => 1, 'done' => 0]);
        expect($this->fake->executed)->toBe([]);
    });
});

it('finds the customer behind a public IP and port, needs a reason, and records every lookup', function () {
    nopIn($this->t, function () {
        $this->fake->sessions = [['session_id' => '*1', 'username' => 'karim01', 'ip' => '100.64.1.5', 'mac' => null, 'uptime_sec' => 60]];
        app(SessionMonitor::class)->poll($this->rid);
        app(StepUp::class)->grant($this->owner->id);
        $log = app(IpLog::class);
        $log->addMapping($this->owner->id, $this->rid, '100.64.1.0/28', '203.0.113.7', 1024, 2047, '2026-12-01 00:00:00');
        $at = '2026-12-08 08:00:30';

        $hits = $log->lookup($this->owner->id, '203.0.113.7', 1500, $at, 'BTRC request #1');
        expect($hits)->toHaveCount(1)->and($hits[0]['customer'])->toBe('Karim');
        expect($log->lookup($this->owner->id, '203.0.113.7', 3000, $at, 'wrong port'))->toBe([]);
        expect($log->lookup($this->owner->id, '100.64.1.5', null, $at, 'direct'))->toHaveCount(1);
        expect(fn () => $log->lookup($this->owner->id, '203.0.113.7', 1500, $at, ' '))->toThrow(PermissionException::class);
        expect(DB::connection('tenant')->table('compliance_lookups')->count())->toBe(3);

        $log->addMapping($this->owner->id, $this->rid, '100.64.1.0/28', '203.0.113.9', 1024, 2047, '2026-12-08 09:00:00'); // block moves: history kept
        expect(DB::connection('tenant')->table('cgnat_mappings')->count())->toBe(2)->and(DB::connection('tenant')->table('cgnat_mappings')->whereNull('effective_to')->count())->toBe(1);
    });
});

it('serves the router detail and IP log pages and their actions', function () {
    $base = 'http://no-a.isp.test/admin';
    $this->actingAs($this->owner)->withSession($this->session)->get("{$base}/routers/{$this->rid}")->assertOk()->assertInertia(fn ($p) => $p->component('admin/RouterShow')->has('rt'));
    $this->actingAs($this->owner)->withSession($this->session)->get("{$base}/compliance")->assertOk()->assertInertia(fn ($p) => $p->component('admin/Compliance'));
    $this->actingAs($this->owner)->withSession($this->session)->post("{$base}/routers/{$this->rid}/tunnel")->assertRedirect()->assertSessionHas('tunnel_script');
    $this->actingAs($this->owner)->withSession($this->session)->post("{$base}/routers/{$this->rid}/snapshots")->assertRedirect();
    $this->actingAs($this->owner)->withSession($this->session)->post("{$base}/routers/{$this->rid}/sync-profiles", ['pool' => ''])->assertRedirect()->assertSessionHas('status');
});
