<?php

declare(strict_types=1);

namespace App\Domain\Auth;

use Illuminate\Support\Facades\Cache;
use Psr\Clock\ClockInterface;

/**
 * Counts failures per key in the (tenant-prefixed) cache. Uses the Cache facade on every call
 * instead of holding a store, so it always follows the current tenant context.
 */
final class LoginThrottle
{
    public function __construct(private readonly ClockInterface $clock) {}

    /** @return int seconds left if locked, otherwise 0 */
    public function lockedFor(string $key): int
    {
        $until = Cache::get("throttle:lock:{$key}");

        return is_int($until) ? max(0, $until - $this->clock->now()->getTimestamp()) : 0;
    }

    public function hit(string $key, int $max, int $decaySeconds): void
    {
        Cache::add("throttle:hits:{$key}", 0, $decaySeconds);
        $n = (int) Cache::increment("throttle:hits:{$key}");
        if ($n >= $max) {
            Cache::put("throttle:lock:{$key}", $this->clock->now()->getTimestamp() + $decaySeconds, $decaySeconds);
        }
    }

    public function clear(string $key): void
    {
        Cache::forget("throttle:hits:{$key}");
        Cache::forget("throttle:lock:{$key}");
    }
}
