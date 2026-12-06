<?php

declare(strict_types=1);

use App\Domain\Auth\TenantUser;
use App\Domain\Auth\UserAdministration;
use App\Domain\Core\Customers;
use App\Domain\Core\Packages;
use App\Domain\Payments\MoneyAccounts;
use App\Domain\Permissions\AccessDenied;
use App\Domain\Permissions\PermissionException;
use App\Domain\Permissions\StepUp;
use App\Domain\Reseller\Resellers;
use App\Domain\Reseller\ResellerWallet;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

function rsIn(Tenant $t, Closure $fn): mixed
{
    return app(TenantContext::class)->run($t->toCurrent(), $fn);
}

/** Debit minus credit across the whole ledger for one account code. */
function rsNet(string $code): int
{
    $r = DB::connection('tenant')->table('journal_lines')->join('ledger_accounts', 'ledger_accounts.id', '=', 'journal_lines.account_id')
        ->where('ledger_accounts.code', $code)->selectRaw('COALESCE(SUM(debit_minor),0) as d, COALESCE(SUM(credit_minor),0) as c')->first();

    return (int) $r->d - (int) $r->c;
}

/** @return array{customer: int, conn: int} */
function rsCustomer(int $owner, int $pkg, string $user, ?int $reseller): array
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
    $this->clock = new MockClock('2026-12-07 08:00:00 UTC');
    app()->instance(ClockInterface::class, $this->clock);
    $this->t = app(TenantRegistrar::class)->register('RS', 'rs-a', new ProvisioningInput('Boss', 'boss@rs-a.test', Hash::make('correct-horse-battery')))->refresh();
    $this->owner = rsIn($this->t, fn () => (int) TenantUser::query()->where('email', 'boss@rs-a.test')->value('id'));
    rsIn($this->t, function () {
        app(StepUp::class)->grant($this->owner);
        $this->pkg = app(Packages::class)->create($this->owner, 'HOME5', 'Home 5', 'pppoe', 5_000, 5_000, 50_000);
        $this->bkash = app(MoneyAccounts::class)->create($this->owner, 'BK1', 'bKash 01711111111', 'bkash', '01711111111');
        $made = app(UserAdministration::class)->create($this->owner, 'Acct', 'acct@rs-a.test', 'accountant', 'Temp-pass-12345');
        $this->acct = (int) $made['id'];
        $made = app(UserAdministration::class)->create($this->owner, 'Sup', 'sup@rs-a.test', 'support', 'Temp-pass-12345');
        $this->support = (int) $made['id'];
    });
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('creates a reseller, sets rates no higher than the package price, and assigns customers without stealing', function () {
    rsIn($this->t, function () {
        $r = app(Resellers::class);
        $id = $r->create($this->owner, ['name' => 'Net Point', 'phone' => '01811111111', 'credit_limit_minor' => 100_000]);
        $other = $r->create($this->owner, ['name' => 'Other Point']);
        expect(DB::connection('tenant')->table('resellers')->where('id', $id)->value('code'))->toBe('RSL-0001');

        $r->setRate($this->owner, $id, $this->pkg, 38_000);
        expect(fn () => $r->setRate($this->owner, $id, $this->pkg, 60_000))->toThrow(PermissionException::class); // above retail
        expect(fn () => $r->setRate($this->owner, $id, $this->pkg, 0))->toThrow(PermissionException::class);

        $a = rsCustomer($this->owner, $this->pkg, 'rs01', null);
        $b = rsCustomer($this->owner, $this->pkg, 'rs02', $other);
        $codes = DB::connection('tenant')->table('customers')->whereIn('id', [$a['customer'], $b['customer']])->pluck('code')->all();
        $res = $r->assign($this->owner, $id, [...$codes, 'NOPE']);
        expect($res['assigned'])->toBe(1)->and($res['skipped'])->toHaveCount(2); // the other reseller's customer and an unknown code stay put
        expect((int) DB::connection('tenant')->table('customers')->where('id', $b['customer'])->value('reseller_id'))->toBe($other);
    });
});

it('credits the wallet only after a second person approves a top-up, once per transaction', function () {
    rsIn($this->t, function () {
        $id = app(Resellers::class)->create($this->owner, ['name' => 'Net Point']);
        $w = app(ResellerWallet::class);

        $topup = $w->requestTopup($this->owner, $id, 100_000, 'bkash', 'TX100', $this->bkash, null);
        expect($w->balance($id))->toBe(0);
        expect(fn () => $w->requestTopup($this->owner, $id, 100_000, 'bkash', 'TX100', $this->bkash, null))->toThrow(PermissionException::class); // same bKash transaction
        expect(fn () => $w->approveTopup($this->owner, $topup))->toThrow(PermissionException::class); // maker cannot be checker

        $w->approveTopup($this->acct, $topup);
        expect($w->balance($id))->toBe(100_000)->and(rsNet('BKASH_CLEARING'))->toBe(100_000)->and(rsNet('RESELLER_WALLET'))->toBe(-100_000);
        expect(fn () => $w->approveTopup($this->acct, $topup))->toThrow(PermissionException::class); // decided once

        $rejected = $w->requestTopup($this->owner, $id, 5_000, 'cash', null, $this->bkash, null);
        $w->rejectTopup($this->acct, $rejected);
        expect($w->balance($id))->toBe(100_000);
        // a rejected transaction id can be tried again
        expect($w->requestTopup($this->owner, $id, 5_000, 'bkash', 'TX200', $this->bkash, null))->toBeInt();
    });
});

it('recharges a customer from the reseller wallet at the wholesale price, and the books balance', function () {
    rsIn($this->t, function () {
        $r = app(Resellers::class);
        $w = app(ResellerWallet::class);
        $id = $r->create($this->owner, ['name' => 'Net Point', 'credit_limit_minor' => 0]);
        $r->setRate($this->owner, $id, $this->pkg, 38_000);
        $x = rsCustomer($this->owner, $this->pkg, 'rs01', $id);
        $w->approveTopup($this->acct, $w->requestTopup($this->owner, $id, 100_000, 'bkash', 'TX1', $this->bkash, null));

        $rid = $w->recharge($this->owner, $id, $x['conn']);
        $row = DB::connection('tenant')->table('recharges')->where('id', $rid)->first();
        expect($row->reseller_id)->toBe($id)->and((int) $row->total_minor)->toBe(38_000)->and((int) $row->retail_minor)->toBe(50_000)->and($row->source)->toBe('reseller');
        expect(DB::connection('tenant')->table('connections')->where('id', $x['conn'])->value('expires_on'))->toBe('2027-01-07');
        expect($w->balance($id))->toBe(62_000)->and(rsNet('REVENUE_SUBSCRIPTION'))->toBe(-38_000); // the ISP earns the wholesale price only
        expect(app(DB::class)::connection('tenant')->table('party_balances')->where('party_type', 'customer')->sum('balance_minor'))->toBe(0); // the customer's own wallet is untouched

        $total = DB::connection('tenant')->table('journal_lines')->selectRaw('SUM(debit_minor) d, SUM(credit_minor) c')->first();
        expect((int) $total->d)->toBe((int) $total->c);

        // paying again before the expiry extends from the old expiry (no lost days), at the wholesale price again
        $w->recharge($this->owner, $id, $x['conn']);
        expect(DB::connection('tenant')->table('connections')->where('id', $x['conn'])->value('expires_on'))->toBe('2027-02-07')->and($w->balance($id))->toBe(24_000);
        // but nobody can pay unlimited months ahead: the validity.max_advance_months ceiling stops it before the wallet does
        $stopped = false;
        for ($i = 0; $i < 6 && ! $stopped; $i++) {
            try {
                $w->recharge($this->owner, $id, $x['conn']);
            } catch (PermissionException) {
                $stopped = true;
            }
        }
        expect($stopped)->toBeTrue();
    });
});

it('refuses a recharge that would pass the credit limit, a stranger\'s customer, a missing rate and a suspended reseller', function () {
    rsIn($this->t, function () {
        $r = app(Resellers::class);
        $w = app(ResellerWallet::class);
        $id = $r->create($this->owner, ['name' => 'Net Point', 'credit_limit_minor' => 20_000]);
        $x = rsCustomer($this->owner, $this->pkg, 'rs01', $id);

        expect(fn () => $w->recharge($this->owner, $id, $x['conn']))->toThrow(PermissionException::class); // no wholesale rate yet
        $r->setRate($this->owner, $id, $this->pkg, 38_000);
        expect(fn () => $w->recharge($this->owner, $id, $x['conn']))->toThrow(PermissionException::class); // 0 - 38 000 < -20 000
        expect($w->balance($id))->toBe(0);

        $w->approveTopup($this->acct, $w->requestTopup($this->owner, $id, 20_000, 'cash', null, $this->bkash, null));
        $w->recharge($this->owner, $id, $x['conn']); // 20 000 - 38 000 = -18 000, inside the limit
        expect($w->balance($id))->toBe(-18_000);

        $stranger = rsCustomer($this->owner, $this->pkg, 'rs02', null);
        expect(fn () => $w->recharge($this->owner, $id, $stranger['conn']))->toThrow(PermissionException::class);

        $r->update($this->owner, $id, ['status' => 'suspended']);
        $y = rsCustomer($this->owner, $this->pkg, 'rs03', $id);
        expect(fn () => $w->recharge($this->owner, $id, $y['conn']))->toThrow(PermissionException::class);
    });
});

it('undoes a reseller recharge: the wholesale price returns and the expiry rolls back', function () {
    rsIn($this->t, function () {
        $r = app(Resellers::class);
        $w = app(ResellerWallet::class);
        $id = $r->create($this->owner, ['name' => 'Net Point']);
        $r->setRate($this->owner, $id, $this->pkg, 38_000);
        $x = rsCustomer($this->owner, $this->pkg, 'rs01', $id);
        $w->approveTopup($this->acct, $w->requestTopup($this->owner, $id, 100_000, 'bkash', 'TX1', $this->bkash, null));
        $rid = $w->recharge($this->owner, $id, $x['conn']);

        app(StepUp::class)->grant($this->owner);
        $w->voidRecharge($this->owner, $rid, 'keyed the wrong customer');
        expect($w->balance($id))->toBe(100_000)->and(rsNet('REVENUE_SUBSCRIPTION'))->toBe(0)
            ->and(DB::connection('tenant')->table('connections')->where('id', $x['conn'])->value('expires_on'))->toBeNull();
        // and the period can be recharged again
        expect($w->recharge($this->owner, $id, $x['conn']))->toBeInt();
    });
});

it('shows a passbook statement and lets support look but not change anything', function () {
    rsIn($this->t, function () {
        $r = app(Resellers::class);
        $w = app(ResellerWallet::class);
        $id = $r->create($this->owner, ['name' => 'Net Point']);
        $r->setRate($this->owner, $id, $this->pkg, 38_000);
        $x = rsCustomer($this->owner, $this->pkg, 'rs01', $id);
        $w->approveTopup($this->acct, $w->requestTopup($this->owner, $id, 100_000, 'bkash', 'TX1', $this->bkash, null));
        $w->recharge($this->owner, $id, $x['conn']);

        $view = $r->show($this->support, $id); // support may view
        expect($view['balance_minor'])->toBe(62_000)->and($view['statement'])->toHaveCount(2)
            ->and($view['statement'][0]['delta_minor'])->toBe(-38_000)->and($view['statement'][0]['balance_minor'])->toBe(62_000)
            ->and($view['statement'][1]['delta_minor'])->toBe(100_000)->and($view['statement'][1]['balance_minor'])->toBe(100_000)
            ->and($view['connections'][0]['wholesale_minor'])->toBe(38_000);

        expect(fn () => $r->create($this->support, ['name' => 'Nope']))->toThrow(AccessDenied::class);
        expect(fn () => $w->requestTopup($this->support, $id, 1_000, 'cash', null, $this->bkash, null))->toThrow(AccessDenied::class);
    });
});
