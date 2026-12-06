<?php

declare(strict_types=1);

use App\Domain\Billing\BillingPolicy;
use App\Domain\Billing\Cycle;
use App\Domain\Billing\Pricing;
use App\Domain\Payments\SmsParser;
use Carbon\CarbonImmutable;

function bmPolicy(string $method = 'daily', string $vatMode = 'exclusive', bool $vat = true, string $rounding = 'nearest_1'): BillingPolicy
{
    return new BillingPolicy($rounding, $vat, 500, $vatMode, true, $method, 'actual_days', 10, 5, 0, true, 'cycle_end', 'service_period', 2);
}

function bmd(string $d): CarbonImmutable
{
    return CarbonImmutable::parse($d);
}

it('finds calendar, custom-day and anniversary periods', function () {
    [$s, $e] = Cycle::periodContaining('calendar_month', 1, bmd('2026-12-20'));
    expect($s->toDateString())->toBe('2026-12-01')->and($e->toDateString())->toBe('2026-12-31');

    [$s, $e] = Cycle::periodContaining('custom_day', 10, bmd('2026-12-05'));
    expect($s->toDateString())->toBe('2026-11-10')->and($e->toDateString())->toBe('2026-12-09');

    [$s, $e] = Cycle::periodContaining('anniversary', 31, bmd('2027-02-10'));
    expect($s->toDateString())->toBe('2027-01-31')->and($e->toDateString())->toBe('2027-02-27');
    [$s, $e] = Cycle::periodContaining('anniversary', 31, bmd('2027-02-28'));
    expect($s->toDateString())->toBe('2027-02-28')->and($e->toDateString())->toBe('2027-03-30');
    [$s] = Cycle::periodContaining('anniversary', 31, bmd('2027-03-31'));
    expect($s->toDateString())->toBe('2027-03-31');
});

it('walks twelve anniversary months from the 31st without ever drifting or overlapping', function () {
    $start = bmd('2027-01-31');
    $prevEnd = null;
    for ($i = 0; $i < 12; $i++) {
        [$s, $e] = Cycle::periodContaining('anniversary', 31, $start);
        expect($s->day)->toBe(min(31, $s->daysInMonth));
        if ($prevEnd !== null) {
            expect($s->toDateString())->toBe($prevEnd->addDay()->toDateString());
        }
        $prevEnd = $e;
        $start = $e->addDay();
    }
});

it('adds months keeping the anchor day (31 Jan, 28 Feb, 31 Mar)', function () {
    expect(Cycle::addMonths(bmd('2027-01-31'), 1, 31)->toDateString())->toBe('2027-02-28')
        ->and(Cycle::addMonths(bmd('2027-02-28'), 1, 31)->toDateString())->toBe('2027-03-31')
        ->and(Cycle::addMonths(bmd('2028-01-31'), 1, 31)->toDateString())->toBe('2028-02-29')
        ->and(Cycle::addMonths(bmd('2026-12-15'), 1, 15)->toDateString())->toBe('2027-01-15');
});

it('prorates a mid-month start the way docs/10 example 1 says', function () {
    // 500 taka, joins 20 December: 12 of 31 days = 193.54 -> whole taka 194
    $p = bmPolicy();
    expect(Pricing::prorate(50_000, bmd('2026-12-01'), bmd('2026-12-31'), bmd('2026-12-20'), $p))->toBe(19_400);
    expect(Pricing::prorate(50_000, bmd('2026-12-01'), bmd('2026-12-31'), bmd('2026-12-01'), $p))->toBe(50_000);
    expect(Pricing::prorate(50_000, bmd('2026-12-01'), bmd('2026-12-31'), bmd('2026-12-31'), $p))->toBe(1_600); // one day: 16.13 -> 16
    expect(Pricing::prorate(50_000, bmd('2026-12-01'), bmd('2026-12-31'), bmd('2026-12-20'), bmPolicy('half_month')))->toBe(25_000);
    expect(Pricing::prorate(50_000, bmd('2026-12-01'), bmd('2026-12-31'), bmd('2026-12-10'), bmPolicy('half_month')))->toBe(50_000);
    expect(Pricing::prorate(50_000, bmd('2026-12-01'), bmd('2026-12-31'), bmd('2026-12-20'), bmPolicy('free_until_next_cycle')))->toBe(0);
    expect(Pricing::prorate(50_000, bmd('2026-12-01'), bmd('2026-12-31'), bmd('2026-12-20'), bmPolicy('full_month')))->toBe(50_000);
});

it('rounds half away from zero, also for negative amounts', function () {
    expect(Pricing::scaled(50, 1, 1, 'nearest_1'))->toBe(100)        // 0.5 taka -> 1
        ->and(Pricing::scaled(-50, 1, 1, 'nearest_1'))->toBe(-100)
        ->and(Pricing::scaled(49, 1, 1, 'nearest_1'))->toBe(0)
        ->and(Pricing::scaled(-49, 1, 1, 'nearest_1'))->toBe(0)
        ->and(Pricing::scaled(101, 1, 1, 'up'))->toBe(200)
        ->and(Pricing::scaled(1, 1, 3, 'none'))->toBe(0)
        ->and(Pricing::scaled(2, 1, 3, 'none'))->toBe(1)
        ->and(Pricing::scaled(250, 1, 1, 'nearest_5'))->toBe(500);
});

it('computes VAT exclusive and inclusive as in docs/10 examples 2 and 3', function () {
    // 450 taxable at 5% = 22.50 -> 23 whole taka
    expect(Pricing::vat(45_000, bmPolicy())['vat'])->toBe(2_300);
    // 500 VAT-inclusive at 5%: 23.81 (rounding none) and the net plus VAT equals the gross
    $v = Pricing::vat(50_000, bmPolicy(vatMode: 'inclusive', rounding: 'none'));
    expect($v['vat'])->toBe(2_381)->and($v['net'] + $v['vat'])->toBe(50_000);
    expect(Pricing::vat(50_000, bmPolicy(vat: false))['vat'])->toBe(0);
});

it('reads bKash and Nagad confirmations and ignores unknown wording', function () {
    $b = SmsParser::parse('bkash', 'You have received Tk 1,500.50 from 01712345678. Fee Tk 0.00. Balance Tk 12,345.00. TrxID 8N7A6B5C4D at 07/12/2026 10:15');
    expect($b)->toMatchArray(['type' => 'credit', 'trx_id' => '8N7A6B5C4D', 'amount_minor' => 150_050, 'sender' => '01712345678', 'balance_minor' => 1_234_500]);

    $n = SmsParser::parse('nagad', 'Money Received. Amount: Tk 500.00 Sender: 01812345678 Ref: C000012 TxnID: 74ABC123 Balance: Tk 2,000.00 07/12/2026 10:15');
    expect($n)->toMatchArray(['type' => 'credit', 'trx_id' => '74ABC123', 'amount_minor' => 50_000, 'sender' => '01812345678', 'reference' => 'C000012']);

    $d = SmsParser::parse('bkash', 'Cash Out Tk 200.00 to 01911111111 successful. Balance Tk 100.00. TrxID 1A2B3C4D5E');
    expect($d['type'] ?? null)->toBe('debit');

    expect(SmsParser::parse('bkash', 'Your bKash offer is waiting for you!'))->toBeNull();
    expect(SmsParser::providerFor('bKash'))->toBe('bkash')->and(SmsParser::providerFor('Scammer'))->toBeNull();
    expect(SmsParser::minor('1,234.5'))->toBe(123_450)->and(SmsParser::minor('7'))->toBe(700);
});
