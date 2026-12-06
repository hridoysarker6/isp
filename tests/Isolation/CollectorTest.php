<?php

declare(strict_types=1);

use App\Domain\Auth\Devices;
use App\Domain\Auth\Http\EnsureSessionIsValid;
use App\Domain\Auth\TenantUser;
use App\Domain\Auth\UserAdministration;
use App\Domain\Collector\CollectorApp;
use App\Domain\Collector\Collectors;
use App\Domain\Core\Customers;
use App\Domain\Payments\MoneyAccounts;
use App\Domain\Permissions\AccessDenied;
use App\Domain\Permissions\PermissionException;
use App\Domain\Permissions\StepUp;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

function clIn(object $t, Closure $fn): mixed
{
    return app(TenantContext::class)->run($t->toCurrent(), $fn);
}

beforeEach(function () {
    config(['cache.default' => 'database']);
    $this->t = app(TenantRegistrar::class)->register('CL', 'cl-a', new ProvisioningInput('Boss', 'boss@cl-a.test', Hash::make('correct-horse-battery')))->refresh();
    $this->session = [EnsureSessionIsValid::SESSION_TENANT => $this->t->uuid];
    $this->url = fn (string $p) => 'http://cl-a.isp.test/'.$p;
    clIn($this->t, function () {
        $this->owner = (int) TenantUser::query()->where('email', 'boss@cl-a.test')->value('id');
        app(StepUp::class)->grant($this->owner);
        $u = app(UserAdministration::class);
        $this->col = (int) $u->create($this->owner, 'Col One', 'c1@cl-a.test', 'collector', 'Temp-pass-12345')['id'];
        $this->col2 = (int) $u->create($this->owner, 'Col Two', 'c2@cl-a.test', 'collector', 'Temp-pass-12345')['id'];
        $this->acct = (int) $u->create($this->owner, 'Acct', 'acct@cl-a.test', 'accountant', 'Temp-pass-12345')['id'];
        DB::connection('tenant')->table('users')->whereIn('id', [$this->col, $this->col2, $this->acct])->update(['must_change_password' => false]);
        $c = app(Customers::class);
        $this->c1 = $c->create($this->owner, ['name' => 'Cust One', 'phone' => '01712345671'])['id'];
        $this->c2 = $c->create($this->owner, ['name' => 'Cust Two', 'phone' => '01712345672'])['id'];
        $this->drawer = app(MoneyAccounts::class)->create($this->owner, 'DRW', 'Office drawer', 'cash_drawer');
        $cs = app(Collectors::class);
        $cs->enrol($this->owner, $this->col, 50_000);
        $cs->assign($this->owner, $this->col, [(string) DB::connection('tenant')->table('customers')->where('id', $this->c1)->value('code')], 'North');
    });
    $this->m = fn (?int $id = null) => clIn($this->t, fn () => app(CollectorApp::class)->membership($id ?? $this->col));
    $this->as = fn (int $id) => clIn($this->t, fn () => TenantUser::query()->findOrFail($id));
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('takes cash only from the collector\'s own customers, counts it on the collector, and a resend is the same payment', function () {
    clIn($this->t, function () {
        $app = app(CollectorApp::class);
        $uuid = (string) Str::uuid();
        $r = $app->receive(($this->m)(), $this->c1, 20_000, $uuid);
        expect($r['duplicate'])->toBeFalse()->and(app(Collectors::class)->cashOnHand((int) ($this->m)()->money_account_id))->toBe(20_000);

        // the same uuid again is the same payment, not a second one
        expect($app->receive(($this->m)(), $this->c1, 20_000, $uuid)['duplicate'])->toBeTrue();
        expect(DB::connection('tenant')->table('payments')->where('channel', 'collector')->count())->toBe(1);
        expect(app(Collectors::class)->cashOnHand((int) ($this->m)()->money_account_id))->toBe(20_000);

        // someone else's customer, and a bad id
        expect(fn () => $app->receive(($this->m)(), $this->c2, 1_000, (string) Str::uuid()))->toThrow(PermissionException::class);
        expect(fn () => $app->receive(($this->m)(), $this->c1, 1_000, 'not-a-uuid'))->toThrow(PermissionException::class);
        // the other collector is not enrolled, so is no collector at all
        expect(($this->m)($this->col2))->toBeNull();
    });
});

it('stops taking cash at the limit until the collector hands cash over, and a second person confirms it', function () {
    clIn($this->t, function () {
        $app = app(CollectorApp::class);
        $cs = app(Collectors::class);
        $acct = (int) ($this->m)()->money_account_id;
        $app->receive(($this->m)(), $this->c1, 30_000, (string) Str::uuid());
        $app->receive(($this->m)(), $this->c1, 15_000, (string) Str::uuid());
        // ৳450 held; limit ৳500: another ৳100 would pass it
        expect(fn () => $app->receive(($this->m)(), $this->c1, 10_000, (string) Str::uuid()))->toThrow(PermissionException::class, 'most cash');

        // hand over: more than held is refused; then a real count
        expect(fn () => $app->submitSettlement(($this->m)(), '1000', null))->toThrow(PermissionException::class);
        $sid = $app->submitSettlement(($this->m)(), '440', 'short by ten');
        expect(fn () => $app->submitSettlement(($this->m)(), '1', null))->toThrow(PermissionException::class); // one at a time

        // nothing has moved yet; the collector cannot approve their own, a collector cannot approve at all
        expect($cs->cashOnHand($acct))->toBe(45_000);
        expect(fn () => $cs->approveSettlement($this->col, $sid, $this->drawer))->toThrow(AccessDenied::class);
        // the owner here is not the submitter; only the right kind of account may receive the cash
        expect(fn () => $cs->approveSettlement($this->owner, $sid, $acct))->toThrow(PermissionException::class);

        $cs->approveSettlement($this->owner, $sid, $this->drawer);
        // ৳440 moved to the drawer; the ৳10 the collector did not bring stays on them
        expect($cs->cashOnHand($acct))->toBe(1_000)->and($cs->cashOnHand($this->drawer))->toBe(44_000);
        expect(fn () => $cs->approveSettlement($this->owner, $sid, $this->drawer))->toThrow(PermissionException::class); // only once

        // there is room again
        $app->receive(($this->m)(), $this->c1, 10_000, (string) Str::uuid());
    });
});

it('lets the ISP dispute a hand-over without moving any cash, and keeps its own cash from approving itself', function () {
    clIn($this->t, function () {
        $app = app(CollectorApp::class);
        $cs = app(Collectors::class);
        $acct = (int) ($this->m)()->money_account_id;
        $app->receive(($this->m)(), $this->c1, 20_000, (string) Str::uuid());
        $sid = $app->submitSettlement(($this->m)(), '200', null);
        $cs->disputeSettlement($this->acct, $sid, 'cash did not arrive');
        expect($cs->cashOnHand($acct))->toBe(20_000)->and(DB::connection('tenant')->table('settlements')->where('id', $sid)->value('status'))->toBe('disputed');
        expect(fn () => $cs->approveSettlement($this->owner, $sid, $this->drawer))->toThrow(PermissionException::class);
        // after a dispute the collector can hand over again
        expect($app->submitSettlement(($this->m)(), '200', null))->toBeInt();
    });
});

it('sends an offline batch once: lines succeed or fail on their own, and sending it again changes nothing', function () {
    clIn($this->t, function () {
        $app = app(CollectorApp::class);
        $old = now()->modify('-2 hours')->toIso8601String();
        $good = (string) Str::uuid();
        $items = [
            ['client_uuid' => $good, 'customer_id' => $this->c1, 'amount_taka' => '120', 'received_at' => $old],
            ['client_uuid' => (string) Str::uuid(), 'customer_id' => $this->c2, 'amount_taka' => '50', 'received_at' => $old],                       // not theirs
            ['client_uuid' => (string) Str::uuid(), 'customer_id' => $this->c1, 'amount_taka' => '50', 'received_at' => now()->modify('-100 hours')->toIso8601String()], // too old
        ];
        $batch = (string) Str::uuid();
        $first = $app->sync(($this->m)(), $batch, $items);
        expect($first[0]['ok'])->toBeTrue()->and($first[1]['ok'])->toBeFalse()->and($first[2]['ok'])->toBeFalse();
        expect($app->sync(($this->m)(), $batch, $items))->toEqual($first);
        expect(DB::connection('tenant')->table('payments')->where('channel', 'collector')->count())->toBe(1);
        expect(app(Collectors::class)->cashOnHand((int) ($this->m)()->money_account_id))->toBe(12_000);
        // the same batch id with different contents is refused
        expect(fn () => $app->sync(($this->m)(), $batch, [$items[0]]))->toThrow(PermissionException::class);
    });
});

it('serves the collector screen over HTTP only to an approved phone of an enrolled, active collector', function () {
    $secret = clIn($this->t, function () {
        $d = app(Devices::class);
        $s = $d->request($this->col, 'Phone', 'UA');
        $d->approve($this->owner, (int) DB::connection('tenant')->table('user_devices')->where('user_id', $this->col)->value('id'));
        $s2 = $d->request($this->col2, 'Phone 2', 'UA'); // col2 is a collector role but not enrolled
        $d->approve($this->owner, (int) DB::connection('tenant')->table('user_devices')->where('user_id', $this->col2)->value('id'));
        $this->secret2 = $s2;

        return $s;
    });

    $u = ($this->as)($this->col);
    $this->actingAs($u)->withSession($this->session)->withCookie(Devices::COOKIE, $secret)->get(($this->url)('collector'))->assertOk()
        ->assertInertia(fn ($p) => $p->component('collector/Home')->where('cash_minor', 0)->has('customers', 1));
    $uuid = (string) Str::uuid();
    $this->actingAs($u)->withSession($this->session)->withCookie(Devices::COOKIE, $secret)->post(($this->url)('collector/receive'), ['customer_id' => $this->c1, 'amount_taka' => '100', 'client_uuid' => $uuid])->assertSessionHasNoErrors();
    $this->actingAs($u)->withSession($this->session)->withCookie(Devices::COOKIE, $secret)->post(($this->url)('collector/sync'), ['batch_uuid' => (string) Str::uuid(),
        'items' => [['client_uuid' => $uuid, 'customer_id' => $this->c1, 'amount_taka' => '100', 'received_at' => now()->toIso8601String()]]], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('results.0.ok', true);
    expect(clIn($this->t, fn () => DB::connection('tenant')->table('payments')->where('channel', 'collector')->count()))->toBe(1);

    // an enrolled-less collector gets nothing, even with an approved phone
    $this->flushSession();
    $this->actingAs(($this->as)($this->col2))->withSession($this->session)->withCookie(Devices::COOKIE, $this->secret2)->get(($this->url)('collector'))->assertForbidden();
    // a suspended collector is shut out at once
    clIn($this->t, fn () => app(Collectors::class)->update($this->owner, $this->col, 50_000, 'suspended'));
    $this->flushSession();
    $this->actingAs($u)->withSession($this->session)->withCookie(Devices::COOKIE, $secret)->get(($this->url)('collector'))->assertForbidden();
    // the collectors' pages are for the ISP only
    $this->flushSession();
    $this->actingAs($u)->withSession($this->session)->get(($this->url)('admin/collectors'))->assertForbidden();
    $this->flushSession();
    $this->actingAs(($this->as)($this->owner))->withSession($this->session)->get(($this->url)('admin/collectors'))->assertOk()->assertInertia(fn ($p) => $p->component('admin/Collectors'));
});
