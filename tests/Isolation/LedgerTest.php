<?php

declare(strict_types=1);

use App\Domain\Ledger\Dto\JournalData;
use App\Domain\Ledger\Dto\JournalLineData as L;
use App\Domain\Ledger\LedgerException;
use App\Domain\Ledger\LedgerService;
use App\Domain\Ledger\LedgerVerifier;
use App\Domain\Ledger\Models\Journal;
use App\Domain\Ledger\Models\JournalLine;
use App\Domain\Ledger\Money;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
    $this->tenant = app(TenantRegistrar::class)->register('Ledger Co', 'ledger-co', new ProvisioningInput('O', 'o@example.test', Hash::make('x-secret-123')))->refresh();
    app(TenantContext::class)->switchTo($this->tenant->toCurrent());
    $this->ledger = app(LedgerService::class);
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->tenant->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->tenant->db_user}'@'%'");
});

function m(int $x): Money
{
    return Money::ofMinor($x);
}

function invoiceJournal(string $key, int $customer, int $amount): JournalData
{
    return new JournalData('invoice', CarbonImmutable::parse('2026-12-05'), $key, [
        L::debit('AR_CUSTOMER', m($amount), 'customer', $customer),
        L::credit('REVENUE_SUBSCRIPTION', m($amount)),
    ], 'invoice', $customer);
}

function inTx(Closure $fn): mixed
{
    return DB::connection('tenant')->transaction($fn);
}

it('seeds the system chart of accounts at provisioning', function () {
    expect(DB::connection('tenant')->table('ledger_accounts')->where('code', 'CUSTOMER_WALLET')->value('type'))->toBe('liability');
});

it('posts a balanced journal and updates the party balance', function () {
    inTx(fn () => $this->ledger->post(invoiceJournal('inv:1', 7, 47300)));

    $bal = DB::connection('tenant')->table('party_balances')->value('balance_minor');
    expect((int) $bal)->toBe(47300)
        ->and((new LedgerVerifier)->totalImbalance())->toBe(0);
});

it('rejects postings outside a transaction', function () {
    $this->ledger->post(invoiceJournal('inv:x', 1, 100));
})->throws(LedgerException::class, 'inside the originating DB transaction');

it('rejects an unbalanced journal', function () {
    inTx(fn () => $this->ledger->post(new JournalData('adjustment', CarbonImmutable::now(), 'bad:1', [
        L::debit('AR_CUSTOMER', m(100), 'customer', 1), L::credit('REVENUE_SUBSCRIPTION', m(99)),
    ])));
})->throws(LedgerException::class, 'not balanced');

it('enforces party rules per account', function () {
    $post = fn (array $lines) => inTx(fn () => $this->ledger->post(new JournalData('adjustment', CarbonImmutable::now(), 'p:'.uniqid(), $lines)));

    expect(fn () => $post([L::debit('AR_CUSTOMER', m(5)), L::credit('REVENUE_SUBSCRIPTION', m(5))]))->toThrow(LedgerException::class, 'needs a customer party')
        ->and(fn () => $post([L::debit('AR_CUSTOMER', m(5), 'reseller', 1), L::credit('REVENUE_SUBSCRIPTION', m(5))]))->toThrow(LedgerException::class)
        ->and(fn () => $post([L::debit('AR_CUSTOMER', m(5), 'customer', 1), L::credit('REVENUE_SUBSCRIPTION', m(5), 'customer', 1)]))->toThrow(LedgerException::class, 'does not take a party')
        ->and(fn () => $post([L::debit('NOPE', m(5)), L::credit('REVENUE_SUBSCRIPTION', m(5))]))->toThrow(LedgerException::class, 'Unknown ledger account');
});

it('is idempotent and rejects a reused key with different content', function () {
    $a = inTx(fn () => $this->ledger->post(invoiceJournal('inv:2', 7, 1000)));
    $b = inTx(fn () => $this->ledger->post(invoiceJournal('inv:2', 7, 1000)));

    expect($b->id)->toBe($a->id)->and(Journal::query()->count())->toBe(1)
        ->and(fn () => inTx(fn () => $this->ledger->post(invoiceJournal('inv:2', 7, 2000))))->toThrow(LedgerException::class, 'different journal');
});

it('rolls everything back if the business transaction fails', function () {
    try {
        inTx(function () {
            $this->ledger->post(invoiceJournal('inv:3', 7, 1000));
            throw new RuntimeException('boom');
        });
    } catch (RuntimeException) {
    }

    expect(Journal::query()->count())->toBe(0)->and(DB::connection('tenant')->table('party_balances')->count())->toBe(0);
});

it('is append-only at model level', function () {
    $j = inTx(fn () => $this->ledger->post(invoiceJournal('inv:4', 7, 1000)));

    expect(fn () => $j->update(['memo' => 'x']))->toThrow(LedgerException::class)
        ->and(fn () => $j->delete())->toThrow(LedgerException::class)
        ->and(fn () => JournalLine::query()->first()->update(['debit_minor' => 1]))->toThrow(LedgerException::class);
});

it('is append-only at DB level when triggers could be created', function () {
    $hasTriggers = DB::connection('tenant')->select("SHOW TRIGGERS LIKE 'journals'") !== [];
    if (! $hasTriggers) {
        $this->markTestSkipped('MySQL account lacks trigger privileges (binary logging); model guard still applies.');
    }
    inTx(fn () => $this->ledger->post(invoiceJournal('inv:5', 7, 1000)));

    expect(fn () => DB::connection('tenant')->table('journal_lines')->update(['debit_minor' => 5]))->toThrow(QueryException::class, 'append-only');
});

it('rejects a line with both sides at DB level', function () {
    inTx(fn () => $this->ledger->post(invoiceJournal('inv:6', 7, 1000)));
    DB::connection('tenant')->table('journal_lines')->insert(['journal_id' => 1, 'account_id' => 1, 'debit_minor' => 5, 'credit_minor' => 5]);
})->throws(QueryException::class);

it('reverses a journal once and nets the balance to zero', function () {
    $j = inTx(fn () => $this->ledger->post(invoiceJournal('inv:7', 9, 5000)));
    $r = inTx(fn () => $this->ledger->reverse($j, 'rev:inv:7', 'wrong customer'));

    expect($r->reversal_of)->toBe($j->id)
        ->and((int) DB::connection('tenant')->table('party_balances')->value('balance_minor'))->toBe(0)
        ->and(fn () => inTx(fn () => $this->ledger->reverse($j, 'rev:inv:7:again')))->toThrow(LedgerException::class, 'already reversed');
});

it('keeps debit = credit and cached balances correct for any random sequence of events', function (int $seed) {
    mt_srand($seed);
    $ledger = $this->ledger;
    $posted = [];

    for ($i = 0; $i < 60; $i++) {
        $customer = mt_rand(1, 4);
        $amount = mt_rand(1, 500000);
        $key = "r:{$seed}:{$i}";
        $kind = mt_rand(0, 4);

        $lines = match ($kind) {
            0 => [L::debit('AR_CUSTOMER', m($amount), 'customer', $customer), L::credit('REVENUE_SUBSCRIPTION', m($amount))],
            1 => [L::debit('CASH_ON_HAND', m($amount), 'money_account', mt_rand(1, 2)), L::credit('AR_CUSTOMER', m($amount), 'customer', $customer)],
            2 => [L::debit('BKASH_CLEARING', m($amount), 'money_account', 3), L::credit('CUSTOMER_WALLET', m($amount), 'customer', $customer)],
            3 => [L::debit('CUSTOMER_WALLET', m($amount), 'customer', $customer), L::credit('AR_CUSTOMER', m($amount), 'customer', $customer)],
            default => [L::debit('AR_CUSTOMER', m($amount + 23), 'customer', $customer), L::credit('UNEARNED_REVENUE', m($amount)), L::credit('VAT_PAYABLE', m(23))],
        };

        $journal = inTx(fn () => $ledger->post(new JournalData('adjustment', CarbonImmutable::parse('2026-12-05'), $key, $lines)));
        $posted[] = $journal;

        if (mt_rand(0, 6) === 0) {
            $victim = $posted[array_rand($posted)];
            if ($victim->type !== 'reversal' && Journal::query()->where('reversal_of', $victim->id)->doesntExist()) {
                inTx(fn () => $ledger->reverse($victim, "rev:{$key}"));
            }
        }
    }

    $v = new LedgerVerifier;
    expect($v->unbalancedJournals())->toBe([])
        ->and($v->partyBalanceMismatches())->toBe([])
        ->and($v->totalImbalance())->toBe(0);
})->with([1, 2, 3, 42, 2026]);
