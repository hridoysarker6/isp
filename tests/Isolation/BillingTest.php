<?php

declare(strict_types=1);

use App\Domain\Auth\TenantUser;
use App\Domain\Billing\BillingConversion;
use App\Domain\Billing\BillingVerifier;
use App\Domain\Billing\Discounts;
use App\Domain\Billing\InvoiceService;
use App\Domain\Billing\Wallets;
use App\Domain\Core\Customers;
use App\Domain\Core\Packages;
use App\Domain\Ledger\LedgerVerifier;
use App\Domain\Payments\IncomingPayments;
use App\Domain\Payments\MoneyAccounts;
use App\Domain\Payments\PaymentService;
use App\Domain\Payments\StatementReconciler;
use App\Domain\Payments\TellerSessions;
use App\Domain\Permissions\AccessDenied;
use App\Domain\Permissions\PermissionException;
use App\Domain\Permissions\StepUp;
use App\Domain\Settings\ScopeType as S;
use App\Domain\Settings\SettingsService;
use App\Domain\Sms\FakeGateway;
use App\Domain\Sms\Messaging;
use App\Domain\Sms\Reminders;
use App\Domain\Sms\SmsGateway;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

function blIn(Tenant $t, Closure $fn): mixed
{
    return app(TenantContext::class)->run($t->toCurrent(), $fn);
}

/** Debit minus credit across the whole ledger for one account code. */
function blNet(string $code): int
{
    $r = DB::connection('tenant')->table('journal_lines')->join('ledger_accounts', 'ledger_accounts.id', '=', 'journal_lines.account_id')
        ->where('ledger_accounts.code', $code)->selectRaw('COALESCE(SUM(debit_minor),0) as d, COALESCE(SUM(credit_minor),0) as c')->first();

    return (int) $r->d - (int) $r->c;
}

/** @return array{customer: int, conn: int} */
function blCustomer(int $owner, int $pkg, string $phone, string $user, string $billingType = 'prepaid_invoice', ?string $activated = null): array
{
    $c = app(Customers::class);
    $made = $c->create($owner, ['name' => 'Cust '.$user, 'phone' => $phone]);
    $conn = $c->addConnection($owner, $made['id'], $pkg, $user);
    DB::connection('tenant')->table('connections')->where('id', $conn['id'])->update([
        'status' => 'active', 'billing_type' => $billingType, 'billing_cycle' => 'calendar_month', 'billing_day' => 1,
        'activated_at' => $activated ?? '2026-12-07 08:00:00',
    ]);

    return ['customer' => $made['id'], 'conn' => $conn['id']];
}

/** AR for a customer must equal what their open invoices say they owe. */
function blArMatchesInvoices(int $customerId): bool
{
    $ar = (int) DB::connection('tenant')->table('party_balances')->join('ledger_accounts', 'ledger_accounts.id', '=', 'party_balances.account_id')
        ->where('ledger_accounts.code', 'AR_CUSTOMER')->where('party_id', $customerId)->value('balance_minor');
    $owed = (int) DB::connection('tenant')->table('invoices')->where('customer_id', $customerId)->whereIn('status', ['issued', 'partial'])
        ->selectRaw('COALESCE(SUM(total_minor - paid_minor - credited_minor - written_off_minor),0) as o')->value('o');

    return $ar === $owed;
}

beforeEach(function () {
    config(['cache.default' => 'database']);
    $this->clock = new MockClock('2026-12-07 08:00:00 UTC');
    app()->instance(ClockInterface::class, $this->clock);
    $this->t = app(TenantRegistrar::class)->register('BL', 'bl-a', new ProvisioningInput('Boss', 'boss@bl-a.test', Hash::make('correct-horse-battery')))->refresh();
    $this->owner = blIn($this->t, fn () => (int) TenantUser::query()->where('email', 'boss@bl-a.test')->value('id'));
    blIn($this->t, fn () => app(StepUp::class)->grant($this->owner));
    $this->pkg = blIn($this->t, fn () => app(Packages::class)->create($this->owner, 'HOME5', 'Home 5', 'pppoe', 5_000, 5_000, 50_000));
    $this->cash = blIn($this->t, fn () => app(MoneyAccounts::class)->create($this->owner, 'DRAWER1', 'Front drawer', 'cash_drawer'));
    $this->bkash = blIn($this->t, fn () => app(MoneyAccounts::class)->create($this->owner, 'BK1', 'bKash 01711111111', 'bkash', '01711111111'));
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('bills a mid-month start pro rata, once, with a balanced ledger', function () {
    blIn($this->t, function () {
        $x = blCustomer($this->owner, $this->pkg, '01712345678', 'rafi01');
        $invoices = app(InvoiceService::class);
        $id = $invoices->generateFor($x['conn']);
        $inv = DB::connection('tenant')->table('invoices')->find($id);

        // 7 Dec to 31 Dec = 25 of 31 days: 500 x 25/31 = 403.2 -> 403 taka
        expect($inv->total_minor)->toBe(40_300)->and($inv->period_start)->toBe('2026-12-01')->and($inv->period_end)->toBe('2026-12-31')
            ->and($inv->due_date)->toBe('2026-12-11')->and($inv->status)->toBe('issued');
        expect(DB::connection('tenant')->table('invoice_items')->where('invoice_id', $id)->value('kind'))->toBe('proration');
        expect(blNet('AR_CUSTOMER'))->toBe(40_300)->and(blNet('REVENUE_SUBSCRIPTION'))->toBe(-40_300);

        // second run and the same day again: nothing new
        expect($invoices->generateFor($x['conn']))->toBeNull();
        expect(DB::connection('tenant')->table('invoices')->count())->toBe(1);
        expect(DB::connection('tenant')->table('connections')->where('id', $x['conn'])->value('next_bill_date'))->toBe('2027-01-01');
        expect(blArMatchesInvoices($x['customer']))->toBeTrue();
    });
});

it('parks an advance invoice in unearned revenue and earns it when the period starts', function () {
    blIn($this->t, function () {
        $x = blCustomer($this->owner, $this->pkg, '01712345678', 'rafi01');
        $invoices = app(InvoiceService::class);
        $invoices->generateFor($x['conn']);
        $this->clock->modify('2026-12-27 08:00:00 UTC'); // 5 days before 1 January
        $id = $invoices->generateFor($x['conn']);
        $inv = DB::connection('tenant')->table('invoices')->find($id);
        expect($inv->period_start)->toBe('2027-01-01')->and($inv->total_minor)->toBe(50_000)->and($inv->revenue_recognized_at)->toBeNull();
        expect(blNet('UNEARNED_REVENUE'))->toBe(-50_000);

        expect($invoices->recognizeRevenue())->toBe(0); // not yet
        $this->clock->modify('2027-01-01 02:00:00 UTC');
        expect($invoices->recognizeRevenue())->toBe(1)->and($invoices->recognizeRevenue())->toBe(0);
        expect(blNet('UNEARNED_REVENUE'))->toBe(0)->and(blNet('REVENUE_SUBSCRIPTION'))->toBe(-90_300);
    });
});

it('adds VAT and a discount the way the docs show (473 taka)', function () {
    blIn($this->t, function () {
        $set = app(SettingsService::class);
        $set->set('tax.registration_type', S::Tenant, 0, 'vat_registered');
        DB::connection('tenant')->table('packages')->where('id', $this->pkg)->update(['vat_applicable' => true]);
        $x = blCustomer($this->owner, $this->pkg, '01712345678', 'rafi01', activated: '2026-12-01 08:00:00');
        DB::connection('tenant')->table('discounts')->insert(['customer_id' => $x['customer'], 'type' => 'fixed', 'value' => 5_000, 'valid_from' => '2026-01-01', 'reason' => 'loyalty', 'created_at' => '2026-12-01 00:00:00']);

        $id = app(InvoiceService::class)->generateFor($x['conn']);
        $inv = DB::connection('tenant')->table('invoices')->find($id);
        // taxable 450 -> VAT 22.50 -> 23; total 450 + 23 = 473
        expect($inv->discount_minor)->toBe(5_000)->and($inv->vat_minor)->toBe(2_300)->and($inv->total_minor)->toBe(47_300);
        expect(blNet('VAT_PAYABLE'))->toBe(-2_300)->and(blNet('DISCOUNT_GIVEN'))->toBe(5_000)->and(blNet('REVENUE_SUBSCRIPTION'))->toBe(-50_000);
    });
});

it('pays the oldest invoice first and splits the rest (docs example 4)', function () {
    blIn($this->t, function () {
        $x = blCustomer($this->owner, $this->pkg, '01712345678', 'rafi01');
        $inv = app(InvoiceService::class);
        $a = $inv->issueManual($this->owner, $x['customer'], 'November', 50_000);
        $this->clock->modify('+1 day');
        $b = $inv->issueManual($this->owner, $x['customer'], 'December', 50_000);
        DB::connection('tenant')->table('invoices')->where('id', $a)->update(['due_date' => '2026-11-15']);

        $r = app(PaymentService::class)->receive($this->owner, $x['customer'], 70_000, 'bkash', 'manual', $this->bkash, 'k1', 'TRX0000001');
        expect($r['allocated_minor'])->toBe(70_000)->and($r['wallet_minor'])->toBe(0);
        $rows = DB::connection('tenant')->table('invoices')->orderBy('id')->get();
        expect($rows[0]->status)->toBe('paid')->and($rows[1]->status)->toBe('partial')->and($rows[1]->paid_minor)->toBe(20_000);
        expect(blNet('BKASH_CLEARING'))->toBe(70_000)->and(blNet('AR_CUSTOMER'))->toBe(30_000)->and(blArMatchesInvoices($x['customer']))->toBeTrue();
        expect(app(LedgerVerifier::class)->unbalancedJournals())->toBeEmpty();
    });
});

it('puts overpayment in the wallet and uses it on the next invoice', function () {
    blIn($this->t, function () {
        $x = blCustomer($this->owner, $this->pkg, '01712345678', 'rafi01');
        $inv = app(InvoiceService::class);
        $inv->issueManual($this->owner, $x['customer'], 'Router', 50_000);
        $r = app(PaymentService::class)->receive($this->owner, $x['customer'], 120_000, 'bkash', 'manual', $this->bkash, 'k1');
        expect($r['wallet_minor'])->toBe(70_000)->and(app(Wallets::class)->balance($x['customer']))->toBe(70_000);
        expect(blNet('CUSTOMER_WALLET'))->toBe(-70_000);

        $next = $inv->issueManual($this->owner, $x['customer'], 'Cable', 30_000); // wallet pays it at once
        expect(DB::connection('tenant')->table('invoices')->find($next)->status)->toBe('paid')->and(app(Wallets::class)->balance($x['customer']))->toBe(40_000);
        expect(blArMatchesInvoices($x['customer']))->toBeTrue();
    });
});

it('returns the same payment for a repeated request or transaction id', function () {
    blIn($this->t, function () {
        $x = blCustomer($this->owner, $this->pkg, '01712345678', 'rafi01');
        $y = blCustomer($this->owner, $this->pkg, '01812345678', 'rafi02');
        $p = app(PaymentService::class);
        $first = $p->receive($this->owner, $x['customer'], 10_000, 'bkash', 'manual', $this->bkash, 'k1', 'TRXAAA111');
        $again = $p->receive($this->owner, $x['customer'], 10_000, 'bkash', 'manual', $this->bkash, 'k1', 'TRXAAA111');
        $sameTrx = $p->receive($this->owner, $x['customer'], 10_000, 'bkash', 'manual', $this->bkash, 'k2', 'TRXAAA111');
        expect($again['duplicate'])->toBeTrue()->and($again['payment_id'])->toBe($first['payment_id'])->and($sameTrx['payment_id'])->toBe($first['payment_id']);
        expect(fn () => $p->receive($this->owner, $y['customer'], 10_000, 'bkash', 'manual', $this->bkash, 'k3', 'TRXAAA111'))->toThrow(PermissionException::class);
        expect(DB::connection('tenant')->table('payments')->count())->toBe(1)->and(blNet('BKASH_CLEARING'))->toBe(10_000);
    });
});

it('reverses a payment completely and reopens its invoice', function () {
    blIn($this->t, function () {
        $x = blCustomer($this->owner, $this->pkg, '01712345678', 'rafi01');
        $id = app(InvoiceService::class)->issueManual($this->owner, $x['customer'], 'Router', 50_000);
        $p = app(PaymentService::class);
        $r = $p->receive($this->owner, $x['customer'], 50_000, 'bkash', 'manual', $this->bkash, 'k1', 'TRXREV0001');
        expect(DB::connection('tenant')->table('invoices')->find($id)->status)->toBe('paid');

        $p->reverse($this->owner, $r['payment_id'], 'wrong customer');
        $inv = DB::connection('tenant')->table('invoices')->find($id);
        expect($inv->status)->toBe('issued')->and($inv->paid_minor)->toBe(0);
        expect(DB::connection('tenant')->table('payments')->find($r['payment_id'])->status)->toBe('reversed')->and(blNet('BKASH_CLEARING'))->toBe(0);
        expect(blArMatchesInvoices($x['customer']))->toBeTrue();
        // the transaction id is free again, so the right payment can be taken
        expect($p->receive($this->owner, $x['customer'], 50_000, 'bkash', 'manual', $this->bkash, 'k2', 'TRXREV0001')['duplicate'])->toBeFalse();
        expect(fn () => $p->reverse($this->owner, $r['payment_id'], 'again'))->toThrow(PermissionException::class);
    });
});

it('refuses to reverse wallet money that was already spent, and refunds only from the wallet', function () {
    blIn($this->t, function () {
        $x = blCustomer($this->owner, $this->pkg, '01712345678', 'rafi01');
        $p = app(PaymentService::class);
        $r = $p->receive($this->owner, $x['customer'], 100_000, 'bkash', 'manual', $this->bkash, 'k1');
        expect($r['wallet_minor'])->toBe(100_000);
        app(InvoiceService::class)->issueManual($this->owner, $x['customer'], 'Router', 70_000); // wallet pays it
        expect(fn () => $p->reverse($this->owner, $r['payment_id'], 'oops'))->toThrow(PermissionException::class);
        expect(fn () => $p->refund($this->owner, $r['payment_id'], 50_000, 'customer left', $this->bkash))->toThrow(PermissionException::class); // only 300 left
        $p->refund($this->owner, $r['payment_id'], 30_000, 'customer left', $this->bkash);
        expect(app(Wallets::class)->balance($x['customer']))->toBe(0)->and(blNet('BKASH_CLEARING'))->toBe(70_000);
    });
});

it('recharges on payment and moves the expiry as the docs examples say', function () {
    blIn($this->t, function () {
        $x = blCustomer($this->owner, $this->pkg, '01712345678', 'rafi01', 'recharge');
        $p = app(PaymentService::class);
        $set = app(SettingsService::class);

        // example 8: 7 Dec payment of the package price -> valid to 7 Jan
        $r = $p->receive($this->owner, $x['customer'], 50_000, 'bkash', 'manual', $this->bkash, 'k1');
        expect($r['recharges'])->toBe(1);
        $conn = DB::connection('tenant')->table('connections')->find($x['conn']);
        expect($conn->expires_on)->toBe('2027-01-07')->and(app(Wallets::class)->balance($x['customer']))->toBe(0);
        expect(blNet('REVENUE_SUBSCRIPTION'))->toBe(-50_000);

        // example 12: partial payment waits in the wallet, the second part completes it, line still active
        $this->clock->modify('2027-01-05 08:00:00 UTC');
        DB::connection('tenant')->table('connections')->where('id', $x['conn'])->update(['service_level' => 'full']);
        $a = $p->receive($this->owner, $x['customer'], 30_000, 'bkash', 'manual', $this->bkash, 'k2');
        expect($a['recharges'])->toBe(0)->and(app(Wallets::class)->balance($x['customer']))->toBe(30_000);
        $b = $p->receive($this->owner, $x['customer'], 20_000, 'bkash', 'manual', $this->bkash, 'k3');
        expect($b['recharges'])->toBe(1);
        // example 9: paid early, extends from the old expiry (no lost days) -> 7 Feb; the new month is earned later
        expect(DB::connection('tenant')->table('connections')->find($x['conn'])->expires_on)->toBe('2027-02-07');
        expect(blNet('UNEARNED_REVENUE'))->toBe(-50_000);

        // reversing the second payment takes the recharge back too
        app(StepUp::class)->grant($this->owner);
        $p->reverse($this->owner, $b['payment_id'], 'bounced');
        expect(DB::connection('tenant')->table('connections')->find($x['conn'])->expires_on)->toBe('2027-01-07')->and(blNet('UNEARNED_REVENUE'))->toBe(0);
        expect(app(Wallets::class)->balance($x['customer']))->toBe(30_000);
        expect(app(LedgerVerifier::class)->unbalancedJournals())->toBeEmpty()->and(app(LedgerVerifier::class)->partyBalanceMismatches())->toBeEmpty();
        unset($set);
    });
});

it('does not give away days the line stayed up after the expiry (docs example 10)', function () {
    blIn($this->t, function () {
        $x = blCustomer($this->owner, $this->pkg, '01712345678', 'rafi01', 'recharge');
        DB::connection('tenant')->table('connections')->where('id', $x['conn'])->update(['expires_on' => '2026-12-01', 'service_level' => 'restricted']);
        // grace 2 days: lines stayed up on 2 and 3 December; customer pays on 7 December after being limited
        $r = app(PaymentService::class)->receive($this->owner, $x['customer'], 50_000, 'bkash', 'manual', $this->bkash, 'k1');
        expect($r['recharges'])->toBe(1);
        expect(DB::connection('tenant')->table('connections')->find($x['conn'])->expires_on)->toBe('2027-01-05');
    });
});

it('credits, voids and writes off invoices with the right postings', function () {
    blIn($this->t, function () {
        $x = blCustomer($this->owner, $this->pkg, '01712345678', 'rafi01');
        $inv = app(InvoiceService::class);
        $a = $inv->issueManual($this->owner, $x['customer'], 'Router', 50_000);
        $inv->creditNote($this->owner, $a, 10_000, 'discount agreed');
        $row = DB::connection('tenant')->table('invoices')->find($a);
        expect($row->credited_minor)->toBe(10_000)->and($row->status)->toBe('partial')->and(blNet('AR_CUSTOMER'))->toBe(40_000);
        expect(fn () => $inv->creditNote($this->owner, $a, 99_999, 'too much'))->toThrow(PermissionException::class);
        expect(fn () => $inv->void($this->owner, $a, 'x'))->toThrow(PermissionException::class); // has a credit note

        $b = $inv->issueManual($this->owner, $x['customer'], 'Cable', 20_000);
        $inv->void($this->owner, $b, 'duplicate');
        expect(DB::connection('tenant')->table('invoices')->find($b)->status)->toBe('void')->and(blNet('AR_CUSTOMER'))->toBe(40_000);

        $inv->writeOff($this->owner, $a, 'customer left');
        expect(DB::connection('tenant')->table('invoices')->find($a)->status)->toBe('written_off')->and(blNet('AR_CUSTOMER'))->toBe(0)->and(blNet('WRITE_OFF_EXPENSE'))->toBe(40_000);
        app(PaymentService::class)->recoverWrittenOff($this->owner, $a, 15_000, $this->cash, 'rec1');
        expect(blNet('BAD_DEBT_RECOVERED'))->toBe(-15_000);
        expect(blArMatchesInvoices($x['customer']))->toBeTrue();
    });
});

it('can void an invoice that the wallet paid, giving the money back', function () {
    blIn($this->t, function () {
        $x = blCustomer($this->owner, $this->pkg, '01712345678', 'rafi01');
        app(PaymentService::class)->receive($this->owner, $x['customer'], 50_000, 'bkash', 'manual', $this->bkash, 'k1');
        $a = app(InvoiceService::class)->issueManual($this->owner, $x['customer'], 'Router', 20_000);
        expect(app(Wallets::class)->balance($x['customer']))->toBe(30_000);
        app(InvoiceService::class)->void($this->owner, $a, 'wrong item');
        expect(app(Wallets::class)->balance($x['customer']))->toBe(50_000);
    });
});

it('adds one late fee invoice per overdue invoice and never a second', function () {
    blIn($this->t, function () {
        $set = app(SettingsService::class);
        $set->set('billing.late_fee.enabled', S::Tenant, 0, true);
        $set->set('billing.late_fee.value', S::Tenant, 0, 5_000);
        $x = blCustomer($this->owner, $this->pkg, '01712345678', 'rafi01');
        $inv = app(InvoiceService::class);
        $a = $inv->issueManual($this->owner, $x['customer'], 'Router', 50_000);
        $this->clock->modify('+30 days');
        expect($inv->applyLateFees())->toBe(1)->and($inv->applyLateFees())->toBe(0);
        $fee = DB::connection('tenant')->table('invoices')->where('type', 'late_fee')->first();
        expect($fee->total_minor)->toBe(5_000)->and(blNet('LATE_FEE_REVENUE'))->toBe(-5_000);
        expect(DB::connection('tenant')->table('invoices')->find($a)->total_minor)->toBe(50_000);
        expect(blArMatchesInvoices($x['customer']))->toBeTrue();
    });
});

it('needs an open teller session for counter cash, and counts the drawer at close', function () {
    blIn($this->t, function () {
        $x = blCustomer($this->owner, $this->pkg, '01712345678', 'rafi01');
        $p = app(PaymentService::class);
        expect(fn () => $p->receive($this->owner, $x['customer'], 10_000, 'cash', 'counter', $this->cash, 'k1'))->toThrow(PermissionException::class);
        $s = app(TellerSessions::class)->open($this->owner, $this->cash, 20_000);
        $p->receive($this->owner, $x['customer'], 10_000, 'cash', 'counter', $this->cash, 'k1');
        $p->receive($this->owner, $x['customer'], 5_000, 'cash', 'counter', $this->cash, 'k2');
        $close = app(TellerSessions::class)->close($this->owner, $s, 34_000);
        expect($close)->toBe(['expected_minor' => 35_000, 'counted_minor' => 34_000, 'difference_minor' => -1_000]);
        expect(blNet('CASH_ON_HAND'))->toBe(15_000);
    });
});

it('takes AIT withheld by a corporate customer and still marks the invoice paid (example 5ক)', function () {
    blIn($this->t, function () {
        $set = app(SettingsService::class);
        $set->set('tax.withholding.enabled', S::Tenant, 0, true);
        $x = blCustomer($this->owner, $this->pkg, '01712345678', 'corp01');
        $id = app(InvoiceService::class)->issueManual($this->owner, $x['customer'], 'Leased line', 1_000_000);
        app(PaymentService::class)->receive($this->owner, $x['customer'], 950_000, 'bank', 'manual', $this->bkash, 'k1', null, null, [['kind' => 'ait', 'amount_minor' => 50_000, 'certificate_no' => null]]);
        expect(DB::connection('tenant')->table('invoices')->find($id)->status)->toBe('paid')->and(blNet('AIT_RECEIVABLE'))->toBe(50_000)->and(blNet('AR_CUSTOMER'))->toBe(0);
        expect(DB::connection('tenant')->table('payment_tax_deductions')->value('status'))->toBe('awaiting_certificate');
    });
});

it('applies the partial and overpay rules only where a person can be asked', function () {
    blIn($this->t, function () {
        $set = app(SettingsService::class);
        $set->set('payment.partial.policy', S::Tenant, 0, 'reject');
        $x = blCustomer($this->owner, $this->pkg, '01712345678', 'rafi01');
        app(InvoiceService::class)->issueManual($this->owner, $x['customer'], 'Router', 50_000);
        $p = app(PaymentService::class);
        expect(fn () => $p->receive($this->owner, $x['customer'], 20_000, 'bkash', 'manual', $this->bkash, 'k1'))->toThrow(PermissionException::class);
        // money that already arrived (gateway/SMS) cannot be turned away
        expect($p->receive(null, $x['customer'], 20_000, 'bkash', 'sms_match', $this->bkash, 'k2', 'TRXP000001')['allocated_minor'])->toBe(20_000);
    });
});

it('matches a forwarded bKash SMS to the customer and applies it', function () {
    blIn($this->t, function () {
        $x = blCustomer($this->owner, $this->pkg, '01712345678', 'rafi01');
        app(InvoiceService::class)->issueManual($this->owner, $x['customer'], 'Router', 50_000);
        $in = app(IncomingPayments::class);
        $dev = $in->registerDevice($this->owner, 'Office phone', $this->bkash);
        $device = $in->deviceFor($dev['token']);
        expect($in->deviceFor('wrong-token'))->toBeNull();

        $sms = 'You have received Tk 500.00 from 01712345678. Fee Tk 0.00. Balance Tk 1,500.00. TrxID 9A8B7C6D5E at 07/12/2026 10:15';
        $r = $in->ingestSms($device, 'bKash', $sms);
        expect($r['status'])->toBe('applied');
        $row = DB::connection('tenant')->table('incoming_payments')->find($r['incoming_id']);
        expect($row->match_confidence)->toBe(95)->and($row->payment_id)->not->toBeNull();
        expect(DB::connection('tenant')->table('invoices')->value('status'))->toBe('paid');

        // the same SMS twice, an unknown sender, and unreadable text never create money
        expect($in->ingestSms($device, 'bKash', $sms)['status'])->toBe('duplicate');
        expect($in->ingestSms($device, 'Scammer', $sms)['status'])->toBe('rejected_sender');
        expect($in->ingestSms($device, 'bKash', 'Win a free phone now')['status'])->toBe('unparsed');
        expect(DB::connection('tenant')->table('payments')->count())->toBe(1);
    });
});

it('leaves a broken balance chain, a wrong amount and a stranger for a person to decide', function () {
    blIn($this->t, function () {
        $x = blCustomer($this->owner, $this->pkg, '01712345678', 'rafi01');
        app(InvoiceService::class)->issueManual($this->owner, $x['customer'], 'Router', 50_000);
        $in = app(IncomingPayments::class);
        $device = $in->deviceFor($in->registerDevice($this->owner, 'Phone', $this->bkash)['token']);

        $first = $in->ingestSms($device, 'bKash', 'You have received Tk 100.00 from 01999999999. Balance Tk 1,000.00. TrxID 1AAAAAAA11');
        expect($first['status'])->toBe('unmatched'); // stranger
        // balance should be 1,000 + 500 = 1,500, but the phone says 9,000: a message went missing or was forged
        $second = $in->ingestSms($device, 'bKash', 'You have received Tk 500.00 from 01712345678. Balance Tk 9,000.00. TrxID 2BBBBBBB22');
        expect($second['status'])->toBe('unmatched');
        $row = DB::connection('tenant')->table('incoming_payments')->find($second['incoming_id']);
        expect($row->chain_status)->toBe('broken')->and($row->matched_customer_id)->toBe($x['customer'])->and(DB::connection('tenant')->table('payments')->count())->toBe(0);

        // a person confirms it, and asks the system to remember the number
        $in->manualMatch($this->owner, $second['incoming_id'], $x['customer'], null, true);
        expect(DB::connection('tenant')->table('invoices')->value('status'))->toBe('paid');
        $in->reject($this->owner, $first['incoming_id'], 'unknown sender');
        expect($in->queue($this->owner))->toBeEmpty();
        expect(fn () => $in->manualMatch($this->owner, $second['incoming_id'], $x['customer']))->toThrow(PermissionException::class);
    });
});

it('verifies SMS payments against a provider statement and flags what does not agree', function () {
    blIn($this->t, function () {
        $in = app(IncomingPayments::class);
        $device = $in->deviceFor($in->registerDevice($this->owner, 'Phone', $this->bkash)['token']);
        $in->ingestSms($device, 'bKash', 'You have received Tk 100.00 from 01999999999. Balance Tk 1,000.00. TrxID 1AAAAAAA11');
        $in->ingestSms($device, 'bKash', 'You have received Tk 200.00 from 01999999998. Balance Tk 1,200.00. TrxID 2BBBBBBB22');
        $csv = "trx_id,amount,date\n1AAAAAAA11,100.00,2026-12-07\n3CCCCCCC33,50.00,2026-12-07\n";
        $r = app(StatementReconciler::class)->import($this->owner, $this->bkash, 'bkash', $csv);
        expect($r['verified'])->toBe(1)->and($r['added'])->toBe(1)->and($r['not_on_statement'])->toBe(['2BBBBBBB22']);
        expect(DB::connection('tenant')->table('incoming_payments')->where('trx_id', '1AAAAAAA11')->value('verified_at'))->not->toBeNull();
    });
});

it('sends SMS only with credit, never in shadow mode, and once per trigger', function () {
    $fake = new FakeGateway;
    app()->instance(SmsGateway::class, $fake);
    blIn($this->t, function () use ($fake) {
        $x = blCustomer($this->owner, $this->pkg, '01712345678', 'rafi01');
        $sms = app(Messaging::class);
        $sms->queue($x['customer'], 'payment_received', ['amount' => '500', 'receipt_no' => 'RCT-1'], 'k1', urgent: true);
        expect($sms->queue($x['customer'], 'payment_received', ['amount' => '500', 'receipt_no' => 'RCT-1'], 'k1'))->toBeNull(); // same trigger twice

        expect($sms->deliver()['held'])->toBe(1); // no credit yet
        $sms->topUp($this->owner, 10);
        expect($sms->deliver()['shadow'])->toBe(1)->and($fake->sent)->toBeEmpty(); // new ISPs start in shadow mode
        expect(DB::connection('tenant')->table('sms_messages')->value('body'))->toContain('Cust rafi01')->toContain('RCT-1');
        expect(Messaging::segments('hello'))->toBe(1)->and(Messaging::segments(str_repeat('ক', 71)))->toBe(2);
    });

    DB::connection('central')->table('tenants')->where('id', $this->t->id)->update(['operating_mode' => 'live']);
    $live = $this->t->refresh();
    blIn($live, function () use ($fake) {
        $x = DB::connection('tenant')->table('customers')->value('id');
        $sms = app(Messaging::class);
        $sms->queue((int) $x, 'payment_received', ['amount' => '700', 'receipt_no' => 'RCT-2'], 'k2', urgent: true);
        expect($sms->deliver()['sent'])->toBe(1)->and($fake->sent)->toHaveCount(1)->and($sms->balance())->toBe(10 - Messaging::segments((string) DB::connection('tenant')->table('sms_messages')->where('dedupe_key', 'k2')->value('body')));
        $fake->down = true;
        $sms->queue((int) $x, 'payment_received', ['amount' => '800', 'receipt_no' => 'RCT-3'], 'k3', urgent: true);
        expect($sms->deliver()['failed'])->toBe(1)->and(DB::connection('tenant')->table('sms_messages')->where('dedupe_key', 'k3')->value('status'))->toBe('queued');
    });
});

it('sends due and expiry reminders once for each day offset', function () {
    blIn($this->t, function () {
        $x = blCustomer($this->owner, $this->pkg, '01712345678', 'rafi01');
        $id = app(InvoiceService::class)->issueManual($this->owner, $x['customer'], 'Router', 50_000);
        DB::connection('tenant')->table('invoices')->where('id', $id)->update(['due_date' => '2026-12-10']); // 3 days from today
        $r = app(Reminders::class);
        expect($r->run()['due'])->toBe(1)->and($r->run()['due'])->toBe(0);
    });
});

it('keeps the ledger consistent after a mixed day of billing and payments', function () {
    blIn($this->t, function () {
        $x = blCustomer($this->owner, $this->pkg, '01712345678', 'rafi01');
        $y = blCustomer($this->owner, $this->pkg, '01812345678', 'rafi02', 'recharge');
        $inv = app(InvoiceService::class);
        $p = app(PaymentService::class);
        $inv->generateAll();
        $p->receive($this->owner, $x['customer'], 25_000, 'bkash', 'manual', $this->bkash, 'k1');
        $p->receive($this->owner, $y['customer'], 125_000, 'bkash', 'manual', $this->bkash, 'k2');
        $inv->issueManual($this->owner, $x['customer'], 'Router', 10_000);
        expect(blArMatchesInvoices($x['customer']))->toBeTrue()->and(blArMatchesInvoices($y['customer']))->toBeTrue();
        expect(app(LedgerVerifier::class)->unbalancedJournals())->toBeEmpty()->and(app(LedgerVerifier::class)->partyBalanceMismatches())->toBeEmpty();
        expect(DB::connection('tenant')->table('billing_runs')->count())->toBe(1);
        expect(app(BillingVerifier::class)->problems())->toBeEmpty();
        DB::connection('tenant')->table('invoices')->where('customer_id', $x['customer'])->limit(1)->update(['paid_minor' => 7]); // tampering shows up
        expect(app(BillingVerifier::class)->problems())->not->toBeEmpty();
    });
});

it('keeps money actions behind permissions', function () {
    blIn($this->t, function () {
        $x = blCustomer($this->owner, $this->pkg, '01712345678', 'rafi01');
        $role = DB::connection('tenant')->table('roles')->where('code', 'collector')->value('id');
        $uid = DB::connection('tenant')->table('users')->insertGetId(['name' => 'Col', 'email' => 'col@bl.test', 'password' => Hash::make('x-long-password-1')]);
        DB::connection('tenant')->table('user_roles')->insert(['user_id' => $uid, 'role_id' => $role]);
        DB::connection('tenant')->table('user_scopes')->insert(['user_id' => $uid, 'role_id' => $role, 'scope_type' => 'all', 'scope_id' => 0]);
        $inv = app(InvoiceService::class)->issueManual($this->owner, $x['customer'], 'Router', 50_000);

        expect(fn () => app(InvoiceService::class)->void($uid, $inv, 'no'))->toThrow(AccessDenied::class);
        expect(fn () => app(InvoiceService::class)->writeOff($uid, $inv, 'no'))->toThrow(AccessDenied::class);
        expect(fn () => app(PaymentService::class)->reverse($uid, 1, 'no'))->toThrow(AccessDenied::class);
        expect(fn () => app(PaymentService::class)->refund($uid, 1, 100, 'no', $this->cash))->toThrow(AccessDenied::class);
        expect(fn () => app(IncomingPayments::class)->registerDevice($uid, 'Phone', $this->bkash))->toThrow(AccessDenied::class);
        expect(DB::connection('tenant')->table('invoices')->find($inv)->status)->toBe('issued');
    });
});

it('gives a standing discount that the next invoice uses, within the role limit', function () {
    blIn($this->t, function () {
        $x = blCustomer($this->owner, $this->pkg, '01712345678', 'rafi01', activated: '2026-12-01 08:00:00');
        app(Discounts::class)->grant($this->owner, $x['customer'], 'percent', 1_000, '2026-12-01', null, 'friend of owner'); // 10%
        $id = app(InvoiceService::class)->generateFor($x['conn']);
        $inv = DB::connection('tenant')->table('invoices')->find($id);
        expect($inv->discount_minor)->toBe(5_000)->and($inv->total_minor)->toBe(45_000);
        expect(fn () => app(Discounts::class)->grant($this->owner, $x['customer'], 'percent', 20_000, '2026-12-01', null, 'too much'))->toThrow(PermissionException::class);
    });
});

it('converts a connection between invoice billing and recharge without losing paid time', function () {
    blIn($this->t, function () {
        $x = blCustomer($this->owner, $this->pkg, '01712345678', 'rafi01');
        $c = app(BillingConversion::class);
        DB::connection('tenant')->table('connections')->where('id', $x['conn'])->update(['paid_until' => '2026-12-31']);
        $preview = $c->preview($this->owner, $x['conn'], 'recharge');
        expect($preview['expires_on'])->toBe('2026-12-31')->and(DB::connection('tenant')->table('connections')->find($x['conn'])->billing_type)->toBe('prepaid_invoice');
        $c->convert($this->owner, $x['conn'], 'recharge');
        $row = DB::connection('tenant')->table('connections')->find($x['conn']);
        expect($row->billing_type)->toBe('recharge')->and($row->expires_on)->toBe('2026-12-31')->and($row->next_bill_date)->toBeNull();
        $c->convert($this->owner, $x['conn'], 'postpaid');
        $row = DB::connection('tenant')->table('connections')->find($x['conn']);
        expect($row->billing_type)->toBe('postpaid')->and($row->next_bill_date)->toBe('2027-01-01')->and($row->expires_on)->toBeNull();
        expect(fn () => $c->convert($this->owner, $x['conn'], 'postpaid'))->toThrow(PermissionException::class);
    });
});
