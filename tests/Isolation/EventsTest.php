<?php

declare(strict_types=1);

use App\Domain\Events\ConsumeEventJob;
use App\Domain\Events\ConsumerRegistry;
use App\Domain\Events\DispatchPendingEventsJob;
use App\Domain\Events\Dto\EventData;
use App\Domain\Events\EventDispatcher;
use App\Domain\Events\EventPublisher;
use App\Domain\Ledger\LedgerException;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Tests\Isolation\Fixtures\CountingConsumer;

beforeEach(function () {
    $this->tenant = app(TenantRegistrar::class)->register('Event Co', 'event-co', new ProvisioningInput('O', 'o@example.test', Hash::make('x-secret-123')))->refresh();
    app(TenantContext::class)->switchTo($this->tenant->toCurrent());
    CountingConsumer::$seen = [];
    CountingConsumer::$fail = false;
    app(ConsumerRegistry::class)->register(new CountingConsumer);
    $this->publisher = app(EventPublisher::class);
    $this->dispatcher = app(EventDispatcher::class);
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->tenant->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->tenant->db_user}'@'%'");
});

function customerCreated(int $customer = 1): EventData
{
    return new EventData('CustomerCreated', 'customer', $customer, ['customer_id' => $customer, 'reseller_id' => null, 'pop_id' => 3]);
}

function tx(Closure $fn): mixed
{
    return DB::connection('tenant')->transaction($fn);
}

function events(): Collection
{
    return DB::connection('tenant')->table('domain_events')->orderBy('id')->get();
}

it('writes the event in the business transaction and drops it on rollback (crash before commit)', function () {
    Queue::fake();
    try {
        tx(function () {
            $this->publisher->publish(customerCreated());
            throw new RuntimeException('crash');
        });
    } catch (RuntimeException) {
    }

    expect(events())->toHaveCount(0);
    Queue::assertNotPushed(DispatchPendingEventsJob::class);
});

it('queues a dispatch hint only after commit and keeps the row pending', function () {
    Queue::fake();
    $id = tx(fn () => $this->publisher->publish(customerCreated()));

    Queue::assertPushed(DispatchPendingEventsJob::class, 1);
    $row = events()->first();
    expect($row->id)->toBe($id)->and($row->status)->toBe('pending')->and($row->version)->toBe(1)
        ->and($row->correlation_id)->not->toBeNull();
});

it('refuses to publish outside a transaction', function () {
    $this->publisher->publish(customerCreated());
})->throws(LedgerException::class);

it('validates the payload against the catalog and rejects secrets', function () {
    $publish = fn (EventData $e) => tx(fn () => $this->publisher->publish($e));

    expect(fn () => $publish(new EventData('Nope', 'customer', 1, [])))->toThrow(InvalidArgumentException::class, 'not in the catalog')
        ->and(fn () => $publish(new EventData('CustomerCreated', 'customer', 1, ['customer_id' => 1])))->toThrow(InvalidArgumentException::class, 'missing')
        ->and(fn () => $publish(new EventData('CustomerCreated', 'customer', 1, ['customer_id' => '1', 'reseller_id' => null, 'pop_id' => null])))->toThrow(InvalidArgumentException::class, 'must be int')
        ->and(fn () => $publish(new EventData('CustomerCreated', 'customer', 1, ['customer_id' => 1, 'reseller_id' => null, 'pop_id' => null, 'meta' => ['nid_number' => '123']])))->toThrow(InvalidArgumentException::class, 'sensitive');
});

it('numbers events per aggregate', function () {
    Queue::fake();
    tx(function () {
        $this->publisher->publish(customerCreated(1));
        $this->publisher->publish(customerCreated(1));
        $this->publisher->publish(customerCreated(2));
    });

    expect(events()->pluck('aggregate_seq')->all())->toBe([1, 2, 1]);
});

it('dispatches pending events to interested consumers only', function () {
    Queue::fake();
    tx(fn () => $this->publisher->publish(customerCreated()));
    tx(fn () => $this->publisher->publish(new EventData('PaymentReversed', 'payment', 5, ['payment_id' => 5])));

    expect($this->dispatcher->dispatchPending())->toBe(2);

    Queue::assertPushed(ConsumeEventJob::class, 1); // only CustomerCreated has a consumer
    expect(events()->pluck('status')->unique()->all())->toBe(['dispatched'])
        ->and($this->dispatcher->dispatchPending())->toBe(0);
});

it('keeps the event pending with backoff when the queue is unreachable', function () {
    Queue::fake();
    tx(fn () => $this->publisher->publish(customerCreated()));

    $broken = Mockery::mock(Dispatcher::class);
    $broken->shouldReceive('dispatch')->andThrow(new RuntimeException('redis down'));
    app()->instance(Dispatcher::class, $broken);
    $count = $this->dispatcher->dispatchPending();
    app()->forgetInstance(Dispatcher::class);

    $row = events()->first();
    expect($count)->toBe(0)->and($row->status)->toBe('pending')->and($row->attempts)->toBe(1)
        ->and($row->last_error)->toContain('redis down')
        ->and($row->available_at)->toBeGreaterThan($row->occurred_at);
});

it('runs a consumer once even when the event is delivered ten times', function () {
    Queue::fake();
    $id = tx(fn () => $this->publisher->publish(customerCreated()));

    for ($i = 0; $i < 10; $i++) {
        (new ConsumeEventJob($id, 'test.counter'))->handle(app(ConsumerRegistry::class), $this->dispatcher);
    }

    expect(CountingConsumer::$seen)->toBe([$id])
        ->and(DB::connection('tenant')->table('processed_events')->count())->toBe(1);
});

it('does not mark an event processed when the consumer fails, so a retry runs it', function () {
    Queue::fake();
    $id = tx(fn () => $this->publisher->publish(customerCreated()));
    $job = new ConsumeEventJob($id, 'test.counter');

    CountingConsumer::$fail = true;
    expect(fn () => $job->handle(app(ConsumerRegistry::class), $this->dispatcher))->toThrow(RuntimeException::class);
    expect(DB::connection('tenant')->table('processed_events')->count())->toBe(0);

    CountingConsumer::$fail = false;
    $job->handle(app(ConsumerRegistry::class), $this->dispatcher);
    expect(CountingConsumer::$seen)->toBe([$id]);
});

it('delivers end to end through the real (sync) queue after commit', function () {
    $id = tx(fn () => $this->publisher->publish(customerCreated()));

    expect(CountingConsumer::$seen)->toBe([$id])
        ->and(events()->first()->status)->toBe('dispatched')
        ->and(app(TenantContext::class)->current()->uuid)->toBe($this->tenant->uuid);
});

it('recovers events whose after-commit hint was lost via events:sweep', function () {
    config(['queue.default' => 'null']); // the hint job is silently dropped
    $id = tx(fn () => $this->publisher->publish(customerCreated()));
    expect(CountingConsumer::$seen)->toBe([])->and(events()->first()->status)->toBe('pending');

    config(['queue.default' => 'sync']);
    app(TenantContext::class)->switchTo(null);
    $this->artisan('events:sweep', ['--sync' => true])->assertSuccessful();
    app(TenantContext::class)->switchTo($this->tenant->toCurrent());

    expect(CountingConsumer::$seen)->toBe([$id]);
});
