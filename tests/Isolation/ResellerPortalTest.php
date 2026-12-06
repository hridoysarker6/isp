<?php

declare(strict_types=1);

use App\Domain\Auth\Http\EnsureSessionIsValid;
use App\Domain\Auth\TenantUser;
use App\Domain\Auth\UserAdministration;
use App\Domain\Core\Customers;
use App\Domain\Core\Packages;
use App\Domain\Payments\MoneyAccounts;
use App\Domain\Permissions\AccessDenied;
use App\Domain\Permissions\PermissionException;
use App\Domain\Permissions\StepUp;
use App\Domain\Reseller\ResellerLogins;
use App\Domain\Reseller\ResellerPortal;
use App\Domain\Reseller\Resellers;
use App\Domain\Reseller\ResellerWallet;
use App\Domain\Service\ServiceActions;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

function rpIn(Tenant $t, Closure $fn): mixed
{
    return app(TenantContext::class)->run($t->toCurrent(), $fn);
}

/** @return array{customer: int, conn: int} */
function rpCustomer(int $owner, int $pkg, string $user, ?int $reseller): array
{
    $c = app(Customers::class);
    $made = $c->create($owner, ['name' => 'Cust '.$user, 'phone' => '01712345678']);
    $conn = $c->addConnection($owner, $made['id'], $pkg, $user);
    DB::connection('tenant')->table('connections')->where('id', $conn['id'])->update(['status' => 'active', 'billing_type' => 'recharge', 'billing_cycle' => 'calendar_month', 'billing_day' => 1, 'activated_at' => '2026-12-07 08:00:00']);
    DB::connection('tenant')->table('customers')->where('id', $made['id'])->update(['reseller_id' => $reseller]);

    return ['customer' => $made['id'], 'conn' => $conn['id']];
}

beforeEach(function () {
    config(['cache.default' => 'database']);
    app()->instance(ClockInterface::class, new MockClock('2026-12-07 08:00:00 UTC'));
    $this->t = app(TenantRegistrar::class)->register('RP', 'rp-a', new ProvisioningInput('Boss', 'boss@rp-a.test', Hash::make('correct-horse-battery')))->refresh();
    $this->session = [EnsureSessionIsValid::SESSION_TENANT => $this->t->uuid];
    $this->url = fn (string $p) => 'http://rp-a.isp.test/'.$p;
    rpIn($this->t, function () {
        $this->owner = (int) TenantUser::query()->where('email', 'boss@rp-a.test')->value('id');
        app(StepUp::class)->grant($this->owner);
        $this->pkg = app(Packages::class)->create($this->owner, 'HOME5', 'Home 5', 'pppoe', 5_000, 5_000, 50_000);
        $this->bkash = app(MoneyAccounts::class)->create($this->owner, 'BK1', 'bKash 01711111111', 'bkash', '01711111111');
        $this->acct = (int) app(UserAdministration::class)->create($this->owner, 'Acct', 'acct@rp-a.test', 'accountant', 'Temp-pass-12345')['id'];

        $r = app(Resellers::class);
        $this->ra = $r->create($this->owner, ['name' => 'Alpha Net', 'credit_limit_minor' => 0]);
        $this->rb = $r->create($this->owner, ['name' => 'Beta Net']);
        $r->setRate($this->owner, $this->ra, $this->pkg, 38_000);
        $r->setRate($this->owner, $this->rb, $this->pkg, 40_000);
        $this->ca = rpCustomer($this->owner, $this->pkg, 'alpha01', $this->ra);
        $this->cb = rpCustomer($this->owner, $this->pkg, 'beta01', $this->rb);

        $logins = app(ResellerLogins::class);
        $this->uOwner = (int) $logins->add($this->owner, $this->ra, 'Alpha Boss', 'boss@alpha.test', 'owner', 'alpha-temp-pass-1')['id'];
        $this->uStaff = (int) $logins->add($this->owner, $this->ra, 'Alpha Clerk', 'clerk@alpha.test', 'staff', 'alpha-temp-pass-2')['id'];
        $this->uBeta = (int) $logins->add($this->owner, $this->rb, 'Beta Boss', 'boss@beta.test', 'owner', 'beta-temp-pass-12')['id'];
        DB::connection('tenant')->table('users')->whereIn('id', [$this->uOwner, $this->uStaff, $this->uBeta])->update(['must_change_password' => false]);
        // the ISP credits Alpha's wallet so there is something to spend
        $w = app(ResellerWallet::class);
        $w->approveTopup($this->acct, $w->requestTopup($this->owner, $this->ra, 100_000, 'bkash', 'TXA', $this->bkash, null));
    });
    $this->as = fn (int $id) => rpIn($this->t, fn () => TenantUser::query()->findOrFail($id));
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('sends a reseller login to its own screen and keeps it out of everything the ISP staff use', function () {
    $u = ($this->as)($this->uOwner);

    $this->actingAs($u)->withSession($this->session)->get(($this->url)('dashboard'))->assertRedirect('/reseller');
    $this->actingAs($u)->withSession($this->session)->get(($this->url)('reseller'))->assertOk()
        ->assertInertia(fn ($p) => $p->component('reseller/Portal')->where('reseller.name', 'Alpha Net')->where('balance_minor', 100_000)->where('can.topup', true)->has('connections', 1));
    // no staff role at all: the admin area, the customer list and the ISP-wide reseller pages are closed
    foreach (['admin/resellers', 'admin/resellers/'.$this->ra, 'admin/billing', 'admin/payments', 'admin/service'] as $path) {
        $this->actingAs($u)->withSession($this->session)->get(($this->url)($path))->assertForbidden();
    }
    // and the ISP's own staff do not get the reseller screen (a clean session: this is a different person's browser)
    $this->flushSession();
    $this->actingAs(($this->as)($this->owner))->withSession($this->session)->get(($this->url)('reseller'))->assertForbidden();
});

it('shows a reseller only its own customers, rates and money', function () {
    $this->actingAs(($this->as)($this->uBeta))->withSession($this->session)->get(($this->url)('reseller'))
        ->assertInertia(fn ($p) => $p->where('reseller.name', 'Beta Net')->where('balance_minor', 0)->has('connections', 1)->where('connections.0.code', rpIn($this->t, fn () => DB::connection('tenant')->table('customers')->where('id', $this->cb['customer'])->value('code')))
            ->where('rates.0.wholesale_price_minor', 40_000)->where('statement', []));
});

it('recharges its own customer at the wholesale price and refuses another reseller\'s customer', function () {
    $u = ($this->as)($this->uStaff); // even the clerk may recharge

    $this->actingAs($u)->withSession($this->session)->post(($this->url)("reseller/connections/{$this->ca['conn']}/recharge"))->assertSessionHasNoErrors();
    rpIn($this->t, function () {
        expect(app(ResellerWallet::class)->balance($this->ra))->toBe(62_000)
            ->and(DB::connection('tenant')->table('connections')->where('id', $this->ca['conn'])->value('expires_on'))->toBe('2027-01-07');
    });

    // Beta's customer is not Alpha's, whatever id the browser sends
    $this->actingAs($u)->withSession($this->session)->post(($this->url)("reseller/connections/{$this->cb['conn']}/recharge"))->assertSessionHasErrors('user');
    rpIn($this->t, fn () => expect(DB::connection('tenant')->table('connections')->where('id', $this->cb['conn'])->value('expires_on'))->toBeNull()->and(app(ResellerWallet::class)->balance($this->ra))->toBe(62_000));
});

it('lets only the reseller owner ask for a top-up, and staff approve it into a chosen account', function () {
    $body = ['amount_taka' => '500', 'method' => 'bkash', 'trx_id' => 'TXNEW1'];
    $this->actingAs(($this->as)($this->uStaff))->withSession($this->session)->post(($this->url)('reseller/topups'), $body)->assertSessionHasErrors('user');
    $this->flushSession();
    $this->actingAs(($this->as)($this->uOwner))->withSession($this->session)->post(($this->url)('reseller/topups'), $body)->assertSessionHasNoErrors();

    rpIn($this->t, function () {
        $w = app(ResellerWallet::class);
        $t = DB::connection('tenant')->table('reseller_topups')->where('trx_id', 'TXNEW1')->first();
        expect($t->status)->toBe('pending')->and($t->source)->toBe('reseller')->and($t->money_account_id)->toBeNull()->and($w->balance($this->ra))->toBe(100_000);

        expect(fn () => $w->approveTopup($this->acct, (int) $t->id))->toThrow(PermissionException::class); // which account did the money land in?
        $w->approveTopup($this->acct, (int) $t->id, $this->bkash);
        expect($w->balance($this->ra))->toBe(150_000);
        expect(fn () => $w->requestTopupFor($this->uOwner, $this->ra, 1_000, 'bkash', 'TXNEW1', null))->toThrow(PermissionException::class); // same transaction again
    });
});

it('stops a disabled login and a suspended reseller', function () {
    rpIn($this->t, function () {
        app(StepUp::class)->grant($this->owner);
        app(ResellerLogins::class)->setActive($this->owner, $this->ra, $this->uStaff, false);
    });
    // a disabled login is signed out on its next request, so it lands on the sign-in page and never on the portal
    $this->actingAs(($this->as)($this->uStaff))->withSession($this->session)->get(($this->url)('reseller'))->assertRedirect(($this->url)('login'));
    $this->flushSession();

    rpIn($this->t, fn () => app(Resellers::class)->update($this->owner, $this->ra, ['status' => 'suspended']));
    $u = ($this->as)($this->uOwner);
    $this->actingAs($u)->withSession($this->session)->get(($this->url)('reseller'))->assertOk()->assertInertia(fn ($p) => $p->where('can.recharge', false)->where('can.topup', false));
    $this->actingAs($u)->withSession($this->session)->post(($this->url)("reseller/connections/{$this->ca['conn']}/recharge"))->assertSessionHasErrors('user');
    $this->actingAs($u)->withSession($this->session)->post(($this->url)('reseller/topups'), ['amount_taka' => '10', 'method' => 'cash'])->assertSessionHasErrors('user');
});

it('does not let a reseller login call the ISP-side services or manage logins', function () {
    rpIn($this->t, function () {
        $r = app(Resellers::class);
        expect(fn () => $r->list($this->uOwner))->toThrow(AccessDenied::class);
        expect(fn () => $r->show($this->uOwner, $this->rb))->toThrow(AccessDenied::class);
        expect(fn () => app(ResellerWallet::class)->approveTopup($this->uOwner, 1))->toThrow(AccessDenied::class);
        expect(fn () => app(ResellerWallet::class)->recharge($this->uOwner, $this->ra, $this->ca['conn']))->toThrow(AccessDenied::class);
        expect(fn () => app(ResellerLogins::class)->add($this->uOwner, $this->ra, 'X', 'x@y.test', 'owner', 'whatever-long-pass'))->toThrow(AccessDenied::class);
        // the portal's own door checks membership, not a role
        expect(app(ResellerPortal::class)->membership($this->owner))->toBeNull()->and((int) app(ResellerPortal::class)->membership($this->uBeta)->reseller_id)->toBe($this->rb);
    });
});

it('lets staff add, disable and reset a reseller login, but only for that reseller', function () {
    rpIn($this->t, function () {
        app(StepUp::class)->grant($this->owner);
        $l = app(ResellerLogins::class);
        expect($l->list($this->owner, $this->ra))->toHaveCount(2);
        expect(fn () => $l->setActive($this->owner, $this->rb, $this->uOwner, false))->toThrow(PermissionException::class); // Alpha's login, Beta's page
        expect(fn () => $l->add($this->owner, $this->ra, 'Dup', 'boss@alpha.test', 'owner', 'another-long-pass'))->toThrow(PermissionException::class);
        expect(fn () => $l->add($this->owner, $this->ra, 'Short', 'short@alpha.test', 'owner', 'short'))->toThrow(PermissionException::class);
        $l->resetPassword($this->owner, $this->ra, $this->uOwner, 'brand-new-temp-pass');
        $row = DB::connection('tenant')->table('users')->where('id', $this->uOwner)->first();
        expect((bool) $row->must_change_password)->toBeTrue()->and(Hash::check('brand-new-temp-pass', (string) $row->password))->toBeTrue();
    });
});

it('lets a reseller sign up its own customer only when the ISP allowed it, and only for a package it has a rate for', function () {
    $m = fn () => rpIn($this->t, fn () => app(ResellerPortal::class)->membership($this->uOwner));
    $in = ['name' => 'New Home', 'phone' => '01812345678', 'address' => 'Road 1', 'package_id' => $this->pkg, 'pppoe_username' => 'newhome1', 'pppoe_password' => 'secret-pass'];

    // off by default
    expect(fn () => rpIn($this->t, fn () => app(ResellerPortal::class)->createCustomer($m(), $in)))->toThrow(PermissionException::class);

    rpIn($this->t, fn () => app(Resellers::class)->update($this->owner, $this->ra, ['can_create_customer' => true]));
    $made = rpIn($this->t, fn () => app(ResellerPortal::class)->createCustomer($m(), $in));

    rpIn($this->t, function () use ($made) {
        $c = DB::connection('tenant')->table('customers')->where('code', $made['code'])->first();
        expect((int) $c->reseller_id)->toBe($this->ra)->and($c->created_by)->toBe($this->uOwner);
        $line = DB::connection('tenant')->table('connections')->where('id', $made['connection_id'])->first();
        // pending until the ISP switches it on, and a recharge line because the reseller pays by wallet
        expect($line->status)->toBe('pending')->and($line->billing_type)->toBe('recharge')->and($line->pppoe_username)->toBe('newhome1');
        expect(app(ResellerPortal::class)->dashboard(app(ResellerPortal::class)->membership($this->uOwner))['pending'])->toHaveCount(1);
        // a pending line cannot be recharged yet
        expect(fn () => app(ResellerWallet::class)->rechargeFor($this->uOwner, $this->ra, $made['connection_id']))->toThrow(PermissionException::class);
    });

    // the same username twice, a package without a rate, a bad phone: all refused and nothing half-made
    $before = rpIn($this->t, fn () => DB::connection('tenant')->table('customers')->count());
    expect(fn () => rpIn($this->t, fn () => app(ResellerPortal::class)->createCustomer($m(), ['pppoe_username' => 'NEWHOME1'] + $in)))->toThrow(PermissionException::class);
    expect(fn () => rpIn($this->t, fn () => app(ResellerPortal::class)->createCustomer($m(), ['pppoe_username' => 'other2', 'phone' => '123'] + $in)))->toThrow(PermissionException::class);
    $pkg2 = rpIn($this->t, fn () => app(Packages::class)->create($this->owner, 'BIG', 'Big', 'pppoe', 10_000, 10_000, 90_000));
    expect(fn () => rpIn($this->t, fn () => app(ResellerPortal::class)->createCustomer($m(), ['pppoe_username' => 'other3', 'package_id' => $pkg2] + $in)))->toThrow(PermissionException::class);
    expect(rpIn($this->t, fn () => DB::connection('tenant')->table('customers')->count()))->toBe($before);

    // over HTTP, as the reseller's own login; a suspended reseller cannot
    $post = ['name' => 'Web Home', 'phone' => '01912345678', 'package_id' => $this->pkg, 'pppoe_username' => 'webhome1', 'pppoe_password' => 'secret-pass'];
    $this->actingAs(($this->as)($this->uOwner))->withSession($this->session)->post(($this->url)('reseller/customers'), $post)->assertSessionHasNoErrors();
    expect(rpIn($this->t, fn () => DB::connection('tenant')->table('connections')->where('pppoe_username', 'webhome1')->exists()))->toBeTrue();
    rpIn($this->t, fn () => app(Resellers::class)->update($this->owner, $this->ra, ['status' => 'suspended']));
    $this->actingAs(($this->as)($this->uOwner))->withSession($this->session)->post(($this->url)('reseller/customers'), ['pppoe_username' => 'webhome2'] + $post)->assertSessionHasErrors('user');
});

it('lets a reseller switch its own line off and on, never another reseller\'s, and never undo an ISP block', function () {
    $m = fn () => rpIn($this->t, fn () => app(ResellerPortal::class)->membership($this->uOwner));
    $portal = fn () => app(ResellerPortal::class);
    $level = fn (int $conn) => rpIn($this->t, fn () => DB::connection('tenant')->table('connections')->where('id', $conn)->value('service_level'));

    expect(fn () => rpIn($this->t, fn () => $portal()->suspend($m(), $this->ca['conn'], 'unpaid')))->toThrow(PermissionException::class); // not allowed yet
    rpIn($this->t, fn () => app(Resellers::class)->update($this->owner, $this->ra, ['can_suspend' => true]));

    rpIn($this->t, fn () => $portal()->suspend($m(), $this->ca['conn'], 'customer asked'));
    expect($level($this->ca['conn']))->toBe('disabled');
    expect(fn () => rpIn($this->t, fn () => $portal()->suspend($m(), $this->ca['conn'], 'again')))->toThrow(PermissionException::class);
    // Beta's line is not Alpha's to touch
    expect(fn () => rpIn($this->t, fn () => $portal()->suspend($m(), $this->cb['conn'], 'nope nope')))->toThrow(PermissionException::class);
    expect(fn () => rpIn($this->t, fn () => $portal()->unsuspend($m(), $this->cb['conn'])))->toThrow(PermissionException::class);

    // a recharge does not undo the reseller's own suspension
    rpIn($this->t, fn () => app(ResellerWallet::class)->rechargeFor($this->uOwner, $this->ra, $this->ca['conn']));
    expect($level($this->ca['conn']))->toBe('disabled');

    rpIn($this->t, fn () => $portal()->unsuspend($m(), $this->ca['conn']));
    expect($level($this->ca['conn']))->toBe('full');

    // an ISP block is the ISP's: the reseller's switch-on does not lift it
    rpIn($this->t, fn () => app(ServiceActions::class)->block($this->owner, $this->ca['conn'], 'abuse complaint', 'disabled'));
    expect(fn () => rpIn($this->t, fn () => $portal()->unsuspend($m(), $this->ca['conn'])))->toThrow(PermissionException::class);
    expect($level($this->ca['conn']))->toBe('disabled');
});
