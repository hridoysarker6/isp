<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use App\Domain\Ledger\Money;
use Carbon\CarbonImmutable;

/** Rounding, proration and VAT. Integers only; one rounding per figure (docs/10 §২, §৪, §৫). */
final class Pricing
{
    /** amount * num / den, rounded once to the tenant's step (poisha). */
    public static function scaled(int $amount, int $num, int $den, string $rounding): int
    {
        $step = match ($rounding) {
            'nearest_1', 'up' => 100,
            'nearest_5' => 500,
            default => 1,
        };
        if ($rounding === 'up' && $amount >= 0 && $num >= 0) {
            $unit = $den * $step;

            return intdiv($amount * $num + $unit - 1, $unit) * $step;
        }

        return Money::mulDivRoundInt($amount, $num, $den * $step) * $step;
    }

    /** Price for the part of a period from $from to the period end. */
    public static function prorate(int $priceMinor, CarbonImmutable $periodStart, CarbonImmutable $periodEnd, CarbonImmutable $from, BillingPolicy $p): int
    {
        if (! $p->prorationEnabled || $from->lessThanOrEqualTo($periodStart)) {
            return $priceMinor;
        }
        $total = $p->daysBasis === '30' ? 30 : Cycle::daysInclusive($periodStart, $periodEnd);
        $remaining = Cycle::daysInclusive($from, $periodEnd);
        if ($p->daysBasis === '30') {
            $remaining = min($remaining, 30);
        }

        return match ($p->prorationMethod) {
            'full_month' => $priceMinor,
            'free_until_next_cycle' => 0,
            'half_month' => $from->day <= 15 ? $priceMinor : self::scaled($priceMinor, 1, 2, $p->rounding),
            default => self::scaled($priceMinor, max(0, $remaining), $total, $p->rounding),
        };
    }

    /**
     * VAT on a taxable amount.
     *
     * @return array{vat: int, net: int} exclusive: net = taxable, vat on top; inclusive: taxable already holds vat
     */
    public static function vat(int $taxable, BillingPolicy $p): array
    {
        if (! $p->vatRegistered || $p->vatRateBp === 0 || $taxable <= 0) {
            return ['vat' => 0, 'net' => $taxable];
        }
        if ($p->vatMode === 'inclusive') {
            $vat = self::scaled($taxable, $p->vatRateBp, 10000 + $p->vatRateBp, $p->rounding);

            return ['vat' => $vat, 'net' => $taxable - $vat];
        }

        return ['vat' => self::scaled($taxable, $p->vatRateBp, 10000, $p->rounding), 'net' => $taxable];
    }
}
