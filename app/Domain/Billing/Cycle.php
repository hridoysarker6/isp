<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** Billing period arithmetic (docs/10 §৩). Dates only, inclusive ends. Clamps to the month's last day; never drifts. */
final class Cycle
{
    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} [start, end] of the period that contains $date */
    public static function periodContaining(string $cycle, int $anchorDay, CarbonImmutable $date): array
    {
        $date = $date->startOfDay();
        if ($cycle === 'calendar_month') {
            return [$date->startOfMonth(), $date->endOfMonth()->startOfDay()];
        }
        if (! in_array($cycle, ['anniversary', 'custom_day'], true)) {
            throw new InvalidArgumentException("Unknown billing cycle {$cycle}.");
        }
        $anchor = max(1, min(31, $anchorDay));
        $thisMonth = self::clamp($date->startOfMonth(), $anchor);
        $start = $date->greaterThanOrEqualTo($thisMonth) ? $thisMonth : self::clamp($date->startOfMonth()->subMonthNoOverflow(), $anchor);

        return [$start, self::nextStart($start, $anchor)->subDay()];
    }

    /** First day of the period after the one that starts on $start. */
    public static function nextStart(CarbonImmutable $start, int $anchorDay, string $cycle = 'anniversary'): CarbonImmutable
    {
        if ($cycle === 'calendar_month') {
            return $start->startOfMonth()->addMonthNoOverflow();
        }

        return self::clamp($start->startOfMonth()->addMonthNoOverflow(), max(1, min(31, $anchorDay)));
    }

    /** $months after $base, keeping the anchor day (docs/10 §২০.৪: 31 Jan -> 28 Feb -> 31 Mar). */
    public static function addMonths(CarbonImmutable $base, int $months, int $anchorDay): CarbonImmutable
    {
        return self::clamp($base->startOfMonth()->addMonthsNoOverflow($months), max(1, min(31, $anchorDay)));
    }

    public static function daysInclusive(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return (int) $from->startOfDay()->diffInDays($to->startOfDay(), false) + 1;
    }

    private static function clamp(CarbonImmutable $firstOfMonth, int $day): CarbonImmutable
    {
        return $firstOfMonth->day(min($day, $firstOfMonth->daysInMonth));
    }
}
