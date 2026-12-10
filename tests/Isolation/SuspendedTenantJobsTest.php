<?php

declare(strict_types=1);

use App\Domain\Events\DispatchPendingEventsJob;
use App\Domain\Events\Dto\EventData;
use App\Domain\Events\EventPublisher;
use App\Domain\Operations\RunTenantTaskJob;
use App\Domain\Operations\TenantTasks;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

beforeEach(function () {
    config(['cache.default' => 'database']);
    app()->instance(ClockInterface::class, new MockClock('2026-12-15 08:00:00 UTC'));
    $this->t = app(TenantRegistrar::class)->register('SJ', 'sj-a', new ProvisioningInput('Boss', 'boss@sj-a.test', Hash::make('correct-horse-battery')))->refresh();
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

function sjStatus(Tenant $t, string $status): Tenant
{
    Tenant::query()->whereKey($t->id)->update(['status' => $status]);

    return $t->refresh();
}

it('skips outward and customer-touching tasks for a suspended ISP, and runs them again once it is open', function () {
    $t = sjStatus($this->t, 'suspended');
    Log::spy();
    foreach (TenantTasks::PAUSED_WHEN_SUSPENDED as $task) {
        app(TenantContext::class)->run($t->toCurrent(), fn () => app()->call([new RunTenantTaskJob($task), 'handle']));
        Log::shouldHaveReceived('info')->with('tenant task skipped, ISP suspended', ['task' => $task])->once();
    }
    expect(TenantTasks::PAUSED_WHEN_SUSPENDED)->each->toBeIn(TenantTasks::NAMES);

    $t = sjStatus($this->t, 'active');
    app(TenantContext::class)->run($t->toCurrent(), fn () => app()->call([new RunTenantTaskJob('sms.deliver'), 'handle']));
    Log::shouldHaveReceived('info')->withArgs(fn (string $m, array $c = []) => $m === 'tenant task finished' && ($c['task'] ?? '') === 'sms.deliver')->once();
});

it('still runs the ISP\'s own housekeeping while suspended', function () {
    $t = sjStatus($this->t, 'suspended');
    Log::spy();
    foreach (['ledger.verify', 'idempotency.prune', 'events.prune'] as $task) {
        expect(TenantTasks::PAUSED_WHEN_SUSPENDED)->not->toContain($task);
        app(TenantContext::class)->run($t->toCurrent(), fn () => app()->call([new RunTenantTaskJob($task), 'handle']));
        Log::shouldHaveReceived('info')->withArgs(fn (string $m, array $c = []) => $m === 'tenant task finished' && ($c['task'] ?? '') === $task)->once();
    }
});

it('leaves a suspended ISP out of the scheduler fan-out for paused tasks only', function () {
    sjStatus($this->t, 'suspended');
    Queue::fake();
    $this->artisan('tenants:run sms.deliver')->expectsOutputToContain('suspended skipped')->assertSuccessful();
    $this->artisan('tenants:run ledger.verify')->doesntExpectOutputToContain('suspended skipped')->assertSuccessful();
});

it('keeps pending events waiting while suspended and sends them once open', function () {
    Queue::fake();
    $t = sjStatus($this->t, 'suspended');
    $status = fn () => DB::connection('tenant')->table('domain_events')->value('status');
    app(TenantContext::class)->run($t->toCurrent(), function () use ($status) {
        DB::connection('tenant')->transaction(fn () => app(EventPublisher::class)->publish(new EventData('CustomerCreated', 'customer', 1, ['customer_id' => 1, 'reseller_id' => null, 'pop_id' => 3])));
        app()->call([new DispatchPendingEventsJob, 'handle']);
        expect($status())->toBe('pending');
    });
    $t = sjStatus($this->t, 'active');
    app(TenantContext::class)->run($t->toCurrent(), function () use ($status) {
        app()->call([new DispatchPendingEventsJob, 'handle']);
        expect($status())->toBe('dispatched');
    });
});
