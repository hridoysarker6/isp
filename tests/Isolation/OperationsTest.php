<?php

declare(strict_types=1);

use App\Domain\Operations\LimitTenantConcurrency;
use App\Domain\Operations\RunTenantTaskJob;
use App\Domain\Tenancy\Backup\TenantBackup;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

function opsTenant(string $slug): Tenant
{
    return app(TenantRegistrar::class)->register(strtoupper($slug), $slug, new ProvisioningInput('Boss', "boss@{$slug}.test", Hash::make('correct-horse-battery')))->refresh();
}

function opsIn(Tenant $t, Closure $fn): mixed
{
    return app(TenantContext::class)->run($t->toCurrent(), $fn);
}

beforeEach(function () {
    config(['cache.default' => 'database', 'tenancy.mysql_bin_dir' => env('MYSQL_BIN_DIR', 'D:/server/bin/mysql/8.4.2/bin')]);
    $this->clock = new MockClock('2026-12-06 08:00:00 UTC');
    app()->instance(ClockInterface::class, $this->clock);
    $this->a = opsTenant('ops-a');
    $this->b = opsTenant('ops-b');
    $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'isp-backup-'.uniqid();
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    foreach ([$this->a, $this->b] as $t) {
        DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$t->db_name.'`');
        DB::connection('central')->statement("DROP USER IF EXISTS '{$t->db_user}'@'%'");
    }
    if (is_dir($this->dir)) {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
    }
});

it('fans a task out as one job per live ISP', function () {
    Bus::fake();
    $this->artisan('tenants:run approvals.expire')->assertSuccessful();
    Bus::assertDispatchedTimes(RunTenantTaskJob::class, Tenant::query()->whereIn('status', ['trial', 'active', 'readonly', 'suspended'])->count());
    $this->artisan('tenants:run nonsense')->assertFailed();
});

it('prunes dispatched events older than the retention and expired idempotency keys, never pending events', function () {
    opsIn($this->a, function () {
        $db = DB::connection('tenant');
        $row = fn (string $id, string $status, string $at) => [
            'id' => $id, 'name' => 'X', 'aggregate_type' => 'x', 'aggregate_id' => (int) substr($id, -2), 'aggregate_seq' => 1, 'payload' => '{}',
            'status' => $status, 'occurred_at' => $at, 'available_at' => $at, 'dispatched_at' => $status === 'dispatched' ? $at : null,
        ];
        $db->table('domain_events')->insert([
            $row('01AAAAAAAAAAAAAAAAAAAAAA01', 'dispatched', '2026-10-01 00:00:00'), // 66 days old
            $row('01AAAAAAAAAAAAAAAAAAAAAA02', 'dispatched', '2026-12-05 00:00:00'), // yesterday
            $row('01AAAAAAAAAAAAAAAAAAAAAA03', 'pending', '2026-10-01 00:00:00'),    // old but pending
        ]);
        $db->table('idempotency_keys')->insert([
            ['scope_key' => str_repeat('a', 64), 'request_hash' => str_repeat('b', 64), 'status' => 'completed', 'expires_at' => '2026-12-01 00:00:00', 'created_at' => '2026-11-24 00:00:00'],
            ['scope_key' => str_repeat('c', 64), 'request_hash' => str_repeat('d', 64), 'status' => 'completed', 'expires_at' => '2026-12-20 00:00:00', 'created_at' => '2026-12-06 00:00:00'],
        ]);
    });

    $this->artisan('tenants:run events.prune --sync')->assertSuccessful();
    $this->artisan('tenants:run idempotency.prune --sync')->assertSuccessful();

    opsIn($this->a, function () {
        expect(DB::connection('tenant')->table('domain_events')->orderBy('id')->pluck('status')->all())->toBe(['dispatched', 'pending'])
            ->and(DB::connection('tenant')->table('idempotency_keys')->count())->toBe(1);
    });
});

it('verifies the ledger nightly and writes the result to the audit log', function () {
    $this->artisan('tenants:run ledger.verify --sync')->assertSuccessful();
    $rows = opsIn($this->a, fn () => DB::connection('tenant')->table('audit_logs')->where('action', 'ledger.verify')->pluck('result')->all());
    expect($rows)->toBe(['allowed']);
});

it('expires overdue approvals through the scheduled task', function () {
    opsIn($this->a, function () {
        DB::connection('tenant')->table('approval_requests')->insert([
            'id' => '01BBBBBBBBBBBBBBBBBBBBBB01', 'action_type' => 't', 'permission' => 'users.manage', 'payload_hash' => str_repeat('a', 64), 'payload' => '{}',
            'requester_id' => 1, 'status' => 'pending', 'expires_at' => '2026-12-05 00:00:00',
        ]);
    });
    $this->artisan('tenants:run approvals.expire --sync')->assertSuccessful();
    expect(opsIn($this->a, fn () => DB::connection('tenant')->table('approval_requests')->value('status')))->toBe('expired');
});

it('lets only N jobs of one ISP run at once', function () {
    $ran = [];
    $job = new class
    {
        public int $released = 0;

        public function release(int $s): void
        {
            $this->released++;
        }
    };
    $mw = new LimitTenantConcurrency(max: 2, retryAfter: 5);

    opsIn($this->a, function () use ($mw, $job, &$ran) {
        // two "running" jobs already hold the slots
        $mw->handle($job, function () use ($mw, $job, &$ran) {
            $mw->handle($job, function () use ($mw, $job, &$ran) {
                $ran[] = 'inner2';
                $mw->handle($job, function () use (&$ran) {
                    $ran[] = 'third';
                });
            });
        });
    });
    expect($ran)->toBe(['inner2'])->and($job->released)->toBe(1);

    // the counter is back to zero afterwards, and another ISP is never counted against
    opsIn($this->b, function () use ($mw, $job, &$ran) {
        $mw->handle($job, function () use (&$ran) {
            $ran[] = 'b';
        });
    });
    expect($ran)->toBe(['inner2', 'b']);
});

it('backs up one ISP with its wrapped keys and restores it, refusing another ISP\'s backup', function () {
    opsIn($this->a, fn () => DB::connection('tenant')->table('users')->insert(['name' => 'Keep', 'email' => 'keep@ops-a.test', 'password' => 'x']));
    opsIn($this->b, fn () => DB::connection('tenant')->table('users')->insert(['name' => 'Other', 'email' => 'other@ops-b.test', 'password' => 'x']));

    $files = app(TenantBackup::class)->backup($this->a, $this->dir);
    $manifest = json_decode((string) file_get_contents($files['manifest']), true);
    expect($manifest['tenant_uuid'])->toBe($this->a->uuid)->and($manifest['data_keys'])->not->toBeEmpty()
        ->and(file_get_contents($files['manifest']))->not->toContain('PRIVATE'); // wrapped keys only

    // later: a mistake and a lost key row
    opsIn($this->a, function () {
        DB::connection('tenant')->table('users')->where('email', 'keep@ops-a.test')->delete();
        DB::connection('tenant')->table('users')->insert(['name' => 'Mistake', 'email' => 'mistake@ops-a.test', 'password' => 'x']);
    });
    DB::connection('central')->table('tenant_data_keys')->where('tenant_id', $this->a->id)->delete();

    app(TenantBackup::class)->restore($this->a, $files['manifest']);

    $emails = opsIn($this->a, fn () => DB::connection('tenant')->table('users')->orderBy('email')->pluck('email')->all());
    expect($emails)->toBe(['boss@ops-a.test', 'keep@ops-a.test'])
        ->and(DB::connection('central')->table('tenant_data_keys')->where('tenant_id', $this->a->id)->count())->toBe(count($manifest['data_keys']))
        ->and(opsIn($this->b, fn () => DB::connection('tenant')->table('users')->where('email', 'other@ops-b.test')->exists()))->toBeTrue();

    expect(fn () => app(TenantBackup::class)->restore($this->b, $files['manifest']))->toThrow(RuntimeException::class, 'different ISP');

    file_put_contents($files['file'], 'tampered', FILE_APPEND);
    expect(fn () => app(TenantBackup::class)->restore($this->a, $files['manifest']))->toThrow(RuntimeException::class, 'damaged');
});

it('answers the health check without any ISP context', function () {
    $this->getJson('http://admin.isp.test/health')->assertOk()->assertJsonPath('status', 'ok')->assertJsonPath('checks.database', 'ok');
});
