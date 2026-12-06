<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use Carbon\CarbonImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;

/** "Today" for billing is the ISP's calendar day in Dhaka (docs/10 §৩), not the UTC day the server stores. */
final class BusinessClock
{
    public const TIMEZONE = 'Asia/Dhaka';

    public function __construct(private readonly ClockInterface $clock) {}

    public function today(): CarbonImmutable
    {
        return $this->dateOf(CarbonImmutable::instance($this->clock->now())->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
    }

    /**
     * The Dhaka calendar day of a UTC timestamp, as a plain date (midnight UTC) so dates compare and add the same everywhere.
     */
    public function dateOf(string $utc): CarbonImmutable
    {
        $local = CarbonImmutable::parse($utc, 'UTC')->setTimezone(new DateTimeZone(self::TIMEZONE));

        return CarbonImmutable::parse($local->format('Y-m-d'), 'UTC');
    }

    /** The current UTC time moved by a modifier such as "+10 minutes". */
    public function nowUtcPlus(string $modifier): string
    {
        return CarbonImmutable::instance($this->clock->now())->setTimezone(new DateTimeZone('UTC'))->modify($modifier)->format('Y-m-d H:i:s');
    }

    public function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now());
    }

    /** A stored UTC timestamp as a moment in time. */
    public function dateTimeOf(string $utc): CarbonImmutable
    {
        return CarbonImmutable::parse($utc, 'UTC');
    }

    public function nowUtc(): string
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
