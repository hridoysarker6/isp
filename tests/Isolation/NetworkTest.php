<?php

declare(strict_types=1);

use App\Domain\Auth\Http\EnsureSessionIsValid;
use App\Domain\Auth\TenantUser;
use App\Domain\Network\Drivers\FakeDriver;
use App\Domain\Network\Drivers\MikroTikDriver;
use App\Domain\Network\Drivers\RouterOsApi;
use App\Domain\Network\NetworkCommands;
use App\Domain\Network\NetworkDriver;
use App\Domain\Network\Routers;
use App\Domain\Operations\TenantTasks;
use App\Domain\Permissions\PermissionException;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

function netIn(Tenant $t, Closure $fn): mixed
{
    return app(TenantContext::class)->run($t->toCurrent(), $fn);
}

beforeEach(function () {
    config(['cache.default' => 'database']);
    $this->clock = new MockClock('2026-12-08 08:00:00 UTC');
    app()->instance(ClockInterface::class, $this->clock);
    $this->fake = new FakeDriver;
    app()->instance(NetworkDriver::class, $this->fake);
    $this->t = app(TenantRegistrar::class)->register('NW', 'nw-a', new ProvisioningInput('Boss', 'boss@nw-a.test', Hash::make('correct-horse-battery')))->refresh();
    $this->owner = netIn($this->t, fn () => TenantUser::query()->where('email', 'boss@nw-a.test')->firstOrFail());
    $this->rid = netIn($this->t, fn () => app(Routers::class)->create($this->owner->id, ['name' => 'core-1', 'host' => '10.99.0.2', 'api_user' => 'isp-api', 'api_password' => 's3cret-pass']));
    $this->session = [EnsureSessionIsValid::SESSION_TENANT => $this->t->uuid];
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('keeps router credentials encrypted and never lists them', function () {
    netIn($this->t, function () {
        $raw = DB::connection('tenant')->table('routers')->first();
        expect($raw->api_password_encrypted)->not->toContain('s3cret-pass')->and($raw->mode)->toBe('shadow')->and($raw->write_owner)->toBe('legacy');
        $row = app(Routers::class)->list($this->owner->id)[0];
        expect($row)->not->toHaveKey('api_password')->and($row['has_credentials'])->toBeTrue();
        expect(fn () => app(Routers::class)->create($this->owner->id, ['name' => 'x', 'host' => '1.2.3.4', 'connectivity' => 'public_api', 'use_ssl' => false]))->toThrow(PermissionException::class);
    });
});

it('does not send anything to a shadow or legacy-owned router, only logs it', function () {
    netIn($this->t, function () {
        $c = app(NetworkCommands::class);
        $c->enqueue($this->rid, 'create_secret', ['username' => 'karim01', 'password' => 'pw'], 'svc:1:1:create');
        expect($c->enqueue($this->rid, 'create_secret', ['username' => 'karim01'], 'svc:1:1:create'))->toBe(1); // same key, queued once
        expect($c->runDue())->toMatchArray(['skipped' => 1, 'done' => 0]);
        expect($this->fake->executed)->toBe([]);
        expect(DB::connection('tenant')->table('network_commands')->value('status'))->toBe('skipped_shadow');
        $log = DB::connection('tenant')->table('shadow_command_log')->where('channel', 'router')->first();
        expect($log->payload)->not->toContain('"pw"');
    });
});

it('refuses to hand writes over until the router is out of shadow and tested', function () {
    netIn($this->t, function () {
        $r = app(Routers::class);
        expect(fn () => $r->setWriteOwner($this->owner->id, $this->rid, 'new'))->toThrow(PermissionException::class);
        $r->setMode($this->owner->id, $this->rid, 'normal');
        expect($r->testConnection($this->owner->id, $this->rid))->toMatchArray(['ok' => true]);
        $r->setWriteOwner($this->owner->id, $this->rid, 'new');
        expect(DB::connection('tenant')->table('routers')->value('write_owner'))->toBe('new');
    });
});

it('runs commands on a router we own, rejections go straight to dead', function () {
    netIn($this->t, function () {
        $r = app(Routers::class);
        $r->setMode($this->owner->id, $this->rid, 'normal');
        $r->testConnection($this->owner->id, $this->rid);
        $r->setWriteOwner($this->owner->id, $this->rid, 'new');
        $c = app(NetworkCommands::class);
        $c->enqueue($this->rid, 'create_secret', ['username' => 'a'], 'k1');
        $this->fake->refuse('remove_secret');
        $c->enqueue($this->rid, 'remove_secret', ['username' => 'b'], 'k2');
        expect($c->runDue())->toMatchArray(['done' => 1, 'failed' => 1]);
        expect($this->fake->executed)->toHaveCount(1);
        expect(DB::connection('tenant')->table('network_commands')->orderBy('id')->pluck('status')->all())->toBe(['succeeded', 'dead']);
    });
});

it('trips the breaker on an unreachable router, keeps cut-off commands waiting, and recovers', function () {
    netIn($this->t, function () {
        $r = app(Routers::class);
        $r->setMode($this->owner->id, $this->rid, 'normal');
        $r->testConnection($this->owner->id, $this->rid);
        $r->setWriteOwner($this->owner->id, $this->rid, 'new');
        $c = app(NetworkCommands::class);
        $this->fake->takeDown($this->rid);
        $c->enqueue($this->rid, 'disable_secret', ['username' => 'a'], 'k1');
        $c->enqueue($this->rid, 'enable_secret', ['username' => 'z'], 'k2');

        expect($c->runDue())->toMatchArray(['waiting' => 2, 'done' => 0]); // second one waits behind the failed first
        for ($i = 0; $i < 5; $i++) {
            $this->clock->modify('+2 hours');
            $c->runDue();
        }
        $router = DB::connection('tenant')->table('routers')->first();
        expect($router->status)->toBe('down')->and($router->breaker_open_until)->not->toBeNull();
        // a disable command never gives up into "dead", however long the router is gone
        expect(DB::connection('tenant')->table('network_commands')->where('command_key', 'k1')->value('status'))->toBe('pending');

        $this->fake->takeDown($this->rid, false);
        $this->clock->modify('+2 hours');
        expect($c->runDue())->toMatchArray(['done' => 2]);
        expect(DB::connection('tenant')->table('routers')->value('failure_streak'))->toBe(0);
    });
});

it('encodes the RouterOS wire protocol and parses uptime', function () {
    expect(bin2hex(RouterOsApi::encodeLength(5)))->toBe('05')
        ->and(bin2hex(RouterOsApi::encodeLength(300)))->toBe('812c')
        ->and(bin2hex(RouterOsApi::encodeSentence(['/login', '=name=a'])))->toBe(bin2hex("\x06/login\x07=name=a\x00"));
    expect(MikroTikDriver::uptime('1d2h3m4s'))->toBe(93784)->and(MikroTikDriver::uptime('45s'))->toBe(45);
});

it('serves the routers page and handles actions over http', function () {
    $this->actingAs($this->owner)->withSession($this->session)->get('http://nw-a.isp.test/admin/routers')->assertOk()
        ->assertInertia(fn ($p) => $p->component('admin/Routers')->has('routers', 1));
    $this->actingAs($this->owner)->withSession($this->session)->post("http://nw-a.isp.test/admin/routers/{$this->rid}/test")->assertRedirect()->assertSessionHas('status');
});

it('delivers queued commands through the scheduled tenant task', function () {
    netIn($this->t, function () {
        app(NetworkCommands::class)->enqueue($this->rid, 'create_secret', ['username' => 'a'], 'k1');
        expect(app(TenantTasks::class)->run('network.dispatch'))->toMatchArray(['skipped' => 1]);
    });
});
