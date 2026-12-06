<?php

declare(strict_types=1);

namespace App\Domain\Permissions;

use App\Domain\Settings\SettingsResolver;
use Illuminate\Support\Facades\Cache;
use Psr\Clock\ClockInterface;

/**
 * Remembers that a user re-verified (password/2FA) recently. The verification itself
 * belongs to the auth layer; it calls grant() after a successful check.
 */
final class StepUp
{
    public function __construct(
        private readonly ClockInterface $clock,
        private readonly SettingsResolver $settings,
    ) {}

    public function grant(int $userId): void
    {
        $ttl = $this->settings->int('security.step_up.window_min') * 60;
        Cache::put($this->key($userId), $this->clock->now()->getTimestamp() + $ttl, $ttl + 60);
    }

    public function isFresh(int $userId): bool
    {
        $until = Cache::get($this->key($userId));

        return is_int($until) && $until >= $this->clock->now()->getTimestamp();
    }

    public function revoke(int $userId): void
    {
        Cache::forget($this->key($userId));
    }

    private function key(int $userId): string
    {
        return "step_up.user.{$userId}";
    }
}
