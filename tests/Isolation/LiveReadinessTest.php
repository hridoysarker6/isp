<?php

declare(strict_types=1);

use App\Domain\Auth\Http\EnsureSessionIsValid;
use App\Domain\Auth\TenantUser;
use App\Domain\Encryption\DataKeyService;
use App\Domain\Encryption\ReencryptTenantJob;
use App\Domain\Permissions\AccessDenied;
use App\Domain\Permissions\PermissionException;
use App\Domain\Permissions\StepUp;
use App\Domain\Service\PayLinks;
use App\Domain\Sms\HostResolver;
use App\Domain\Sms\HttpSmsGateway;
use App\Domain\Sms\SmsFailed;
use App\Domain\Sms\SmsGatewayAccount;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;

function lrIn(Tenant $t, Closure $fn): mixed
{
    return app(TenantContext::class)->run($t->toCurrent(), $fn);
}

/** A gateway whose DNS says: sms.example.test is public, anything else is inside our network. */
function lrGateway(): HttpSmsGateway
{
    $hosts = new class extends HostResolver
    {
        protected function lookup(string $host): array
        {
            return $host === 'sms.example.test' ? ['93.184.216.34'] : ['10.0.0.5'];
        }
    };

    return new HttpSmsGateway(app(SmsGatewayAccount::class), $hosts);
}

/** @return array{url: string, method: string, format: string, number_format: string, params: string, success_text: string} */
function lrConfig(array $over = []): array
{
    return $over + ['url' => 'https://sms.example.test/send', 'method' => 'post', 'format' => 'form', 'number_format' => 'international', 'params' => "api_key=KEY-123456-SECRET\nto={to}\nmsg={message}", 'success_text' => 'SUCCESS'];
}

beforeEach(function () {
    config(['cache.default' => 'database']);
    $this->t = app(TenantRegistrar::class)->register('LR', 'lr-a', new ProvisioningInput('Boss', 'boss@lr-a.test', Hash::make('correct-horse-battery')))->refresh();
    $this->owner = lrIn($this->t, fn () => (int) TenantUser::query()->where('email', 'boss@lr-a.test')->value('id'));
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('needs the password again before the SMS provider is saved', function () {
    lrIn($this->t, function () {
        expect(fn () => app(SmsGatewayAccount::class)->save($this->owner, lrConfig()))->toThrow(AccessDenied::class);
        app(StepUp::class)->grant($this->owner);
        app(SmsGatewayAccount::class)->save($this->owner, lrConfig());
        expect(DB::connection('tenant')->table('sms_gateway')->count())->toBe(1);
    });
});

it('refuses an address with a key in it, parameters without the placeholders, and a saved key sent to another host', function () {
    lrIn($this->t, function () {
        $acc = app(SmsGatewayAccount::class);
        app(StepUp::class)->grant($this->owner);
        expect(fn () => $acc->save($this->owner, lrConfig(['url' => 'https://sms.example.test/send?key=abc'])))->toThrow(PermissionException::class);
        expect(fn () => $acc->save($this->owner, lrConfig(['url' => 'ftp://sms.example.test/send'])))->toThrow(PermissionException::class);
        expect(fn () => $acc->save($this->owner, lrConfig(['params' => "api_key=abc\nto={to}"])))->toThrow(PermissionException::class);

        $acc->save($this->owner, lrConfig());
        // blank parameters keep the saved ones on the same host...
        $acc->save($this->owner, lrConfig(['params' => '', 'url' => 'https://sms.example.test/v2/send']));
        // ...but never follow the key to a different host
        expect(fn () => $acc->save($this->owner, lrConfig(['params' => '', 'url' => 'https://other.example.test/send'])))->toThrow(PermissionException::class);
    });
});

it('never hands the parameter values back, only their names', function () {
    lrIn($this->t, function () {
        app(StepUp::class)->grant($this->owner);
        app(SmsGatewayAccount::class)->save($this->owner, lrConfig());
        $view = app(SmsGatewayAccount::class)->view($this->owner);
        expect($view['param_names'])->toBe(['api_key', 'to', 'msg'])->and(json_encode($view))->not->toContain('KEY-123456-SECRET');
        $raw = (string) DB::connection('tenant')->table('sms_gateway')->value('config_encrypted');
        expect($raw)->toStartWith('tk:')->and($raw)->not->toContain('KEY-123456-SECRET');
    });
});

it('sends customer SMS only after a test SMS went through with what is saved', function () {
    Http::fake(['sms.example.test/*' => Http::response('SUCCESS 1', 200)]);
    lrIn($this->t, function () {
        app(StepUp::class)->grant($this->owner);
        $acc = app(SmsGatewayAccount::class);
        $gw = lrGateway();
        $acc->save($this->owner, lrConfig());
        expect(fn () => $gw->send('01712345678', 'Hello'))->toThrow(SmsFailed::class); // not tested yet

        expect($acc->test($this->owner, '01712345678', $gw)['ok'])->toBeTrue();
        $gw->send('01712345678', 'Your bill is due');
        Http::assertSent(fn ($r) => $r['to'] === '8801712345678' && $r['msg'] === 'Your bill is due' && $r['api_key'] === 'KEY-123456-SECRET');

        // editing the details puts the gate back
        $acc->save($this->owner, lrConfig(['params' => '', 'method' => 'get']));
        expect(fn () => $gw->send('01712345678', 'Hello'))->toThrow(SmsFailed::class);
    });
});

it('reports a provider refusal without leaking the key, and refuses an address inside our network', function () {
    Http::fake(['sms.example.test/*' => Http::response('ERROR bad key KEY-123456-SECRET', 200)]);
    lrIn($this->t, function () {
        app(StepUp::class)->grant($this->owner);
        $acc = app(SmsGatewayAccount::class);
        $gw = lrGateway();
        $acc->save($this->owner, lrConfig());
        $result = $acc->test($this->owner, '01712345678', $gw);
        expect($result['ok'])->toBeFalse()->and($result['message'])->not->toContain('KEY-123456-SECRET');

        $acc->save($this->owner, lrConfig(['url' => 'https://intranet.example.test/send', 'params' => "k=abcdef123\nto={to}\nm={message}"]));
        $inner = $acc->test($this->owner, '01712345678', $gw);
        expect($inner['ok'])->toBeFalse()->and($inner['message'])->toContain('cannot be reached');
        Http::assertSentCount(1); // the second one never left
    });
});

it('writes the number the way the provider wants it', function () {
    expect(HttpSmsGateway::number('01712345678', 'international'))->toBe('8801712345678')
        ->and(HttpSmsGateway::number('+8801712345678', 'international'))->toBe('8801712345678')
        ->and(HttpSmsGateway::number('8801712345678', 'local'))->toBe('01712345678')
        ->and(HttpSmsGateway::number('017-1234 5678', 'local'))->toBe('01712345678');
});

it('re-encrypts the SMS provider details when the data key is rotated', function () {
    lrIn($this->t, function () {
        app(StepUp::class)->grant($this->owner);
        $acc = app(SmsGatewayAccount::class);
        $acc->save($this->owner, lrConfig());
        DB::connection('tenant')->table('sms_gateway')->update(['last_test_ok' => true]);

        app(DataKeyService::class)->rotate($this->t);
        ReencryptTenantJob::dispatchSync();

        expect((string) DB::connection('tenant')->table('sms_gateway')->value('config_encrypted'))->toStartWith('tk:2:')
            ->and($acc->runtime()['url'])->toBe('https://sms.example.test/send');
    });
});

it('builds the pay link on the ISP own address, not on whatever host the job runs under', function () {
    lrIn($this->t, function () {
        $uuid = '11111111-1111-4111-8111-111111111111';
        expect(app(PayLinks::class)->url($uuid))->toStartWith('http://lr-a.isp.test/pay/'.$uuid);

        DB::connection('central')->table('tenant_domains')->where('tenant_id', $this->t->id)->update(['is_primary' => false]);
        DB::connection('central')->table('tenant_domains')->insert(['tenant_id' => $this->t->id, 'domain' => 'bill.lr-a.example', 'type' => 'custom', 'is_primary' => true, 'created_at' => now(), 'updated_at' => now()]);
        expect(app(PayLinks::class)->url($uuid))->toStartWith('http://bill.lr-a.example/pay/'.$uuid);
    });
});

it('switches the ISP to live and back from Settings, only after the password is asked again', function () {
    $owner = lrIn($this->t, function () {
        DB::connection('tenant')->table('users')->where('id', $this->owner)->update(['must_change_password' => false]);

        return TenantUser::query()->findOrFail($this->owner);
    });
    $put = fn (string $mode) => $this->actingAs($owner)->withSession([EnsureSessionIsValid::SESSION_TENANT => $this->t->uuid])
        ->put('http://lr-a.isp.test/admin/operating-mode', ['mode' => $mode]);

    $put('live')->assertSessionHasErrors('step_up');
    expect(Tenant::query()->find($this->t->id)->operating_mode)->toBe('shadow');

    lrIn($this->t, fn () => app(StepUp::class)->grant($this->owner));
    $put('live')->assertSessionHasNoErrors();
    expect(Tenant::query()->find($this->t->id)->operating_mode)->toBe('live');

    $put('shadow')->assertSessionHasNoErrors();
    expect(Tenant::query()->find($this->t->id)->operating_mode)->toBe('shadow');
    $put('maybe')->assertSessionHasErrors('mode');
});
