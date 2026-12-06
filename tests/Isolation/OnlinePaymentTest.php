<?php

declare(strict_types=1);

use App\Domain\Auth\TenantUser;
use App\Domain\Billing\InvoiceService;
use App\Domain\Core\Customers;
use App\Domain\Core\Packages;
use App\Domain\Payments\Gateways\Decimal;
use App\Domain\Payments\Gateways\GatewayAccounts;
use App\Domain\Payments\Gateways\PaymentIntents;
use App\Domain\Payments\MoneyAccounts;
use App\Domain\Permissions\PermissionException;
use App\Domain\Permissions\StepUp;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

const OP_BKASH = ['username' => 'm', 'password' => 'p', 'app_key' => 'k', 'app_secret' => 's'];
const OP_SSL = ['store_id' => 'shop1', 'store_password' => 'pw'];

beforeEach(function () {
    config(['cache.default' => 'database', 'tenancy.central_host' => 'admin.isp.test']);
    $this->clock = new MockClock('2026-12-07 04:00:00 UTC');
    app()->instance(ClockInterface::class, $this->clock);
    $this->t = app(TenantRegistrar::class)->register('OP', 'op-a', new ProvisioningInput('Boss', 'boss@op-a.test', Hash::make('correct-horse-battery')))->refresh();
    $this->in = fn (Closure $fn) => app(TenantContext::class)->run($this->t->toCurrent(), $fn);
    $this->owner = ($this->in)(fn () => (int) TenantUser::query()->where('email', 'boss@op-a.test')->value('id'));
    ($this->in)(function () {
        app(StepUp::class)->grant($this->owner);
        $pkg = app(Packages::class)->create($this->owner, 'HOME5', 'Home 5', 'pppoe', 5_000, 5_000, 50_000);
        $this->account = app(MoneyAccounts::class)->create($this->owner, 'BK1', 'bKash merchant', 'bkash');
        $c = app(Customers::class);
        $made = $c->create($this->owner, ['name' => 'Rafi', 'phone' => '01712345678']);
        $conn = $c->addConnection($this->owner, $made['id'], $pkg, 'rafi01');
        DB::connection('tenant')->table('connections')->where('id', $conn['id'])->update(['status' => 'active', 'billing_type' => 'prepaid_invoice', 'billing_cycle' => 'calendar_month', 'billing_day' => 1, 'activated_at' => '2026-12-01 08:00:00']);
        app(InvoiceService::class)->generateFor($conn['id']);
        $this->customer = $made['id'];
        $this->conn = $conn['id'];
        $this->uuid = (string) DB::connection('tenant')->table('connections')->where('id', $conn['id'])->value('uuid');
        $this->owed = (int) DB::connection('tenant')->table('invoices')->where('connection_id', $conn['id'])->value('total_minor');
    });
    $this->host = 'http://op-a.isp.test';
    // Http::fake() stacks: the first stub that matches wins, so each new scene starts from a clean client
    $this->fakeHttp = function ($stub): void {
        app()->forgetInstance(Factory::class);
        Facade::clearResolvedInstance(Factory::class);
        Http::fake($stub);
    };
    // a signed link on this ISP's own host, as the SMS would carry
    $this->signed = function (string $name, array $args = []) {
        URL::forceRootUrl($this->host);
        $url = URL::signedRoute($name, $args);
        URL::forceRootUrl(null);

        return $url;
    };
    $this->setup = fn (string $provider, array $creds, string $mode = 'live') => ($this->in)(function () use ($provider, $creds, $mode) {
        $g = app(GatewayAccounts::class);
        $g->save($this->owner, $provider, $mode, $creds, $this->account);
        ($this->fakeHttp)(['*' => Http::response(['id_token' => 'tok', 'APIConnect' => 'DONE'], 200)]);
        $g->test($this->owner, $provider);
        $g->setEnabled($this->owner, $provider, true);
    });
    $this->payments = fn () => ($this->in)(fn () => DB::connection('tenant')->table('payments')->where('channel', 'gateway')->get()->all());
    $this->intent = fn () => ($this->in)(fn () => DB::connection('tenant')->table('payment_intents')->orderByDesc('id')->first());
    // the provider as it answers while a payment moves: create, then status
    $this->bkashSays = function (string $state, ?int $amount = null) {
        $self = $this;
        ($this->fakeHttp)(function ($r) use ($state, $amount, $self) {
            $url = $r->url();
            if (str_contains($url, '/token/grant')) {
                return Http::response(['id_token' => 'tok']);
            }
            if (str_contains($url, '/checkout/create')) {
                return Http::response(['bkashURL' => 'https://pay.bka.sh/p/1', 'paymentID' => 'PID1']);
            }
            if (str_contains($url, '/execute')) {
                return Http::response(['statusCode' => '0000']);
            }

            return Http::response(['transactionStatus' => $state, 'trxID' => 'TRX1', 'currency' => 'BDT', 'amount' => Decimal::fromMinor($amount ?? $self->owed), 'merchantInvoiceNumber' => ($self->intent)()->uuid]);
        });
    };
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->table('gateway_webhook_inbox')->where('tenant_id', $this->t->id)->delete();
    DB::connection('central')->table('gateway_webhook_routes')->where('tenant_id', $this->t->id)->delete();
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('takes a bKash payment once, however many times the customer or the provider comes back', function () {
    ($this->setup)('bkash', OP_BKASH);
    ($this->bkashSays)('Completed');

    $this->post(($this->signed)('pay.online', ['uuid' => $this->uuid]), ['provider' => 'bkash'])->assertRedirect('https://pay.bka.sh/p/1');
    $intent = ($this->intent)();
    expect($intent->status)->toBe('redirected')->and((int) $intent->amount_minor)->toBe($this->owed)->and($intent->provider_ref)->toBe('PID1');
    Http::assertSent(fn ($r) => str_contains($r->url(), '/checkout/create') && $r['merchantInvoiceNumber'] === $intent->uuid && $r['amount'] === Decimal::fromMinor($this->owed));

    // pressing "pay" again before finishing goes to the same payment, not a second one
    $this->post(($this->signed)('pay.online', ['uuid' => $this->uuid]), ['provider' => 'bkash'])->assertRedirect('https://pay.bka.sh/p/1');
    expect(($this->in)(fn () => DB::connection('tenant')->table('payment_intents')->count()))->toBe(1);

    $this->get("{$this->host}/pay/return/{$intent->uuid}?paymentID=PID1&status=success")->assertRedirect()->assertSessionHas('status', fn ($s) => str_contains($s, 'Payment received'));
    $this->get("{$this->host}/pay/return/{$intent->uuid}?paymentID=PID1&status=success")->assertRedirect();
    $payments = ($this->payments)();
    expect($payments)->toHaveCount(1)->and((int) $payments[0]->amount_minor)->toBe($this->owed)->and($payments[0]->method)->toBe('bkash')->and($payments[0]->trx_id)->toBe('TRX1')
        ->and(($this->intent)()->status)->toBe('succeeded')->and(($this->in)(fn () => (int) DB::connection('tenant')->table('invoices')->where('connection_id', $this->conn)->value('paid_minor')))->toBe($this->owed);
});

it('never reads the outcome from the link the customer comes back on', function () {
    ($this->setup)('bkash', OP_BKASH);
    ($this->bkashSays)('Initiated');
    $this->post(($this->signed)('pay.online', ['uuid' => $this->uuid]), ['provider' => 'bkash']);
    $uuid = ($this->intent)()->uuid;

    // the link says "success", bKash says nothing was paid
    $this->get("{$this->host}/pay/return/{$uuid}?paymentID=PID1&status=success")->assertRedirect();
    expect(($this->payments)())->toHaveCount(0)->and(($this->intent)()->status)->toBe('pending');

    ($this->bkashSays)('Failed');
    $this->get("{$this->host}/pay/return/{$uuid}?status=failure")->assertRedirect();
    expect(($this->intent)()->status)->toBe('failed')->and(($this->payments)())->toHaveCount(0);
});

it('keeps a sandbox payment out of the ledger', function () {
    ($this->setup)('bkash', OP_BKASH, 'sandbox');
    ($this->bkashSays)('Completed');
    $this->post(($this->signed)('pay.online', ['uuid' => $this->uuid]), ['provider' => 'bkash']);
    $this->get("{$this->host}/pay/return/".($this->intent)()->uuid.'?status=success')->assertRedirect();

    expect(($this->intent)()->status)->toBe('test_succeeded')->and(($this->payments)())->toHaveCount(0)
        ->and(($this->in)(fn () => (int) DB::connection('tenant')->table('invoices')->where('connection_id', $this->conn)->value('paid_minor')))->toBe(0);
});

it('flags a different amount and a payment that arrives after the time ran out, and still takes the money', function () {
    ($this->setup)('bkash', OP_BKASH);
    ($this->bkashSays)('Completed', 10_000);
    $this->post(($this->signed)('pay.online', ['uuid' => $this->uuid]), ['provider' => 'bkash']);
    $uuid = ($this->intent)()->uuid;
    $this->get("{$this->host}/pay/return/{$uuid}?status=success")->assertRedirect();
    $p = ($this->payments)();
    expect((int) $p[0]->amount_minor)->toBe(10_000)->and(($this->intent)()->flag)->toBe('amount_mismatch');

    // a second customer attempt that the sweep closed as expired, and the money turns up afterwards
    ($this->in)(fn () => DB::connection('tenant')->table('payment_intents')->truncate());
    ($this->in)(fn () => DB::connection('tenant')->table('payments')->delete());
    ($this->in)(fn () => DB::connection('tenant')->table('invoices')->where('connection_id', $this->conn)->update(['paid_minor' => 0, 'status' => 'issued']));
    ($this->bkashSays)('Initiated');
    $this->post(($this->signed)('pay.online', ['uuid' => $this->uuid]), ['provider' => 'bkash']);
    $this->clock->modify('+2 hours');
    expect(($this->in)(fn () => app(PaymentIntents::class)->reconcile()))->toBe(['asked' => 1, 'expired' => 1]);
    expect(($this->intent)()->status)->toBe('expired');
    ($this->bkashSays)('Completed');
    $this->get("{$this->host}/pay/return/".($this->intent)()->uuid.'?status=success')->assertRedirect();
    $i = ($this->intent)();
    expect([$i->status, $i->flag, $i->failure_reason])->toBe(['succeeded', 'late_success', null]);
    expect(($this->payments)())->toHaveCount(1);
});

it('asks about payments still open, a few minutes after they started', function () {
    ($this->setup)('bkash', OP_BKASH);
    ($this->bkashSays)('Initiated');
    $this->post(($this->signed)('pay.online', ['uuid' => $this->uuid]), ['provider' => 'bkash']);
    $this->clock->modify('+10 minutes');
    ($this->bkashSays)('Completed');
    expect(($this->in)(fn () => app(PaymentIntents::class)->reconcile()))->toBe(['asked' => 1, 'expired' => 0])
        ->and(($this->intent)()->status)->toBe('succeeded')->and(($this->payments)())->toHaveCount(1);
});

it('takes an SSLCommerz payment from the webhook, once, and tells nobody what it did not recognise', function () {
    ($this->setup)('sslcommerz', OP_SSL);
    ($this->fakeHttp)(function ($r) {
        if (str_contains($r->url(), 'gwprocess')) {
            return Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => 'https://sandbox.sslcommerz.com/pay/1', 'sessionkey' => 'SK1']);
        }

        return Http::response(['status' => 'VALID', 'tran_id' => ($this->intent)()->uuid, 'amount' => Decimal::fromMinor($this->owed), 'currency_type' => 'BDT', 'bank_tran_id' => 'BANK1', 'val_id' => 'V1']);
    });
    $this->post(($this->signed)('pay.online', ['uuid' => $this->uuid]), ['provider' => 'sslcommerz'])->assertRedirect('https://sandbox.sslcommerz.com/pay/1');
    $uuid = ($this->intent)()->uuid;
    Http::assertSent(fn ($r) => str_contains($r->url(), 'gwprocess') && $r['tran_id'] === $uuid && str_contains((string) $r['ipn_url'], '/hooks/sslcommerz/'));

    $hook = ($this->in)(fn () => app(GatewayAccounts::class)->webhookUrl('sslcommerz', 'http'));
    expect($hook)->toStartWith('http://admin.isp.test/hooks/sslcommerz/');
    $body = ['tran_id' => $uuid, 'val_id' => 'V1', 'status' => 'VALID'];
    $this->post($hook, $body)->assertOk();
    $this->post($hook, $body)->assertOk(); // the provider retries: still one payment, one row
    $payments = ($this->payments)();
    expect($payments)->toHaveCount(1)->and($payments[0]->method)->toBe('card')->and((int) $payments[0]->amount_minor)->toBe($this->owed)
        ->and(DB::connection('central')->table('gateway_webhook_inbox')->where('tenant_id', $this->t->id)->count())->toBe(1)
        ->and(DB::connection('central')->table('gateway_webhook_inbox')->where('tenant_id', $this->t->id)->value('status'))->toBe('processed');

    $this->post('http://admin.isp.test/hooks/sslcommerz/wrong-token', $body)->assertNotFound();
    $this->post('http://admin.isp.test/hooks/paypal/'.basename($hook), $body)->assertNotFound();
});

it('writes down a webhook it cannot place and still answers OK', function () {
    ($this->setup)('sslcommerz', OP_SSL);
    $hook = ($this->in)(fn () => app(GatewayAccounts::class)->webhookUrl('sslcommerz', 'http'));
    $this->post($hook, ['hello' => 'world'])->assertOk();
    $this->post($hook, ['tran_id' => '11111111-1111-1111-1111-111111111111', 'val_id' => 'V9'])->assertOk(); // an intent we never made
    $rows = DB::connection('central')->table('gateway_webhook_inbox')->where('tenant_id', $this->t->id)->orderBy('id')->pluck('status')->all();
    expect($rows)->toBe(['ignored', 'failed'])->and(($this->payments)())->toHaveCount(0);
});

it('offers only the providers that are on and able to charge, and shows them on the pay page', function () {
    ($this->setup)('bkash', OP_BKASH);
    ($this->in)(function () {
        $g = app(GatewayAccounts::class);
        $g->save($this->owner, 'sslcommerz', 'live', OP_SSL, $this->account); // saved but never tested: stays off
        expect(app(PaymentIntents::class)->available())->toBe(['bkash']);
        expect(fn () => app(PaymentIntents::class)->start($this->uuid, 'sslcommerz', 'http'))->toThrow(PermissionException::class, 'This way of paying is not available.');
        expect(fn () => app(PaymentIntents::class)->start($this->uuid, 'nagad', 'http'))->toThrow(PermissionException::class);
    });
    $this->get(($this->signed)('pay.show', ['uuid' => $this->uuid]))->assertOk()->assertInertia(fn ($p) => $p->component('PayNow')->where('pay.online.0.provider', 'bkash')->where('pay.online.0.label', 'bKash')->has('pay.online_url'));

    // nothing owed, nothing to pay
    ($this->in)(fn () => DB::connection('tenant')->table('invoices')->where('connection_id', $this->conn)->update(['status' => 'paid']));
    $this->post(($this->signed)('pay.online', ['uuid' => $this->uuid]), ['provider' => 'bkash'])->assertSessionHasErrors('user');
    $this->post("{$this->host}/pay/{$this->uuid}/online", ['provider' => 'bkash'])->assertForbidden(); // not signed
});

it('turns amounts into poisha without rounding', function () {
    expect(Decimal::toMinor('100'))->toBe(10000)->and(Decimal::toMinor('100.5'))->toBe(10050)->and(Decimal::toMinor('100.0000'))->toBe(10000)->and(Decimal::fromMinor(10005))->toBe('100.05')
        ->and(fn () => Decimal::toMinor('100.005'))->toThrow(PermissionException::class)->and(fn () => Decimal::toMinor('-5'))->toThrow(PermissionException::class);
});
