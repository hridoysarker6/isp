<?php

declare(strict_types=1);

namespace App\Domain\Service;

use Carbon\CarbonImmutable;

/**
 * The one place that turns "why is this line limited" into "what should it be". A pure function:
 * no database, no clock of its own, no side effects, so every combination can be tested (docs/12 §২.৩).
 *
 * Service level is never set directly. Holds are added and removed, and the level falls out of them.
 */
final class ServiceStateResolver
{
    public const FULL = 'full';

    public const RESTRICTED = 'restricted';

    public const DISABLED = 'disabled';

    /** Hold reasons the billing engine owns; staff cannot remove them by hand (use promise, exemption or a discount). */
    public const BILLING_REASONS = ['billing_overdue', 'validity_expired'];

    public const REASONS = ['billing_overdue', 'validity_expired', 'reseller_funds', 'kyc_pending', 'manual_admin', 'abuse_legal', 'fraud_hold', 'customer_pause', 'migration_hold', 'reseller_suspend'];

    private const RANK = [self::FULL => 0, self::RESTRICTED => 1, self::DISABLED => 2];

    /**
     * @param  list<array{reason_code: string, level: string, deferred_until?: ?string, expires_at?: ?string}>  $holds  active (not cleared) holds; times are UTC "Y-m-d H:i:s"
     */
    public function resolve(string $lifecycle, array $holds, CarbonImmutable $now): ServiceState
    {
        if ($lifecycle === 'pending' || $lifecycle === 'terminated') {
            return new ServiceState(self::DISABLED, [], null, noop: true);
        }
        foreach ($holds as $h) {
            if ($h['reason_code'] === 'migration_hold') {
                return new ServiceState(self::FULL, ['migration_hold'], null, noop: true); // someone else owns this line during cutover
            }
        }

        $level = self::FULL;
        $reasons = [];
        $next = null;
        foreach ($holds as $h) {
            $deferred = isset($h['deferred_until']) ? $this->at($h['deferred_until']) : null;
            $expires = isset($h['expires_at']) ? $this->at($h['expires_at']) : null;
            if ($expires !== null && $expires <= $now) {
                continue; // the hold has run out; the sweep clears it, until then it has no effect
            }
            if ($deferred !== null && $deferred > $now) {
                $next = $this->earlier($next, $deferred); // promise or part-payment: the hold waits, then bites
                if ($expires !== null) {
                    $next = $this->earlier($next, $expires);
                }

                continue;
            }
            if ($expires !== null) {
                $next = $this->earlier($next, $expires);
            }
            $reasons[] = $h['reason_code'];
            if ((self::RANK[$h['level']] ?? 0) > self::RANK[$level]) {
                $level = $h['level'];
            }
        }
        if ($lifecycle === 'paused') {
            $level = self::DISABLED; // a paused line is off whatever else is going on
        }

        return new ServiceState($level, $reasons, $next);
    }

    /**
     * The billing ladder (docs/12 §৩.১): which level a billing hold has reached after `$daysIntoHold` days.
     * `suspend.action` is the preset: restricted_profile never goes past restricted, disable_secret skips it, both uses both steps.
     */
    public static function ladderLevel(string $action, int $daysIntoHold, int $escalateAfterDays): string
    {
        return match ($action) {
            'disable_secret' => self::DISABLED,
            'restricted_profile' => self::RESTRICTED,
            default => $daysIntoHold >= $escalateAfterDays ? self::DISABLED : self::RESTRICTED,
        };
    }

    /** True when `$a` takes more service away than `$b`. */
    public static function harsher(string $a, string $b): bool
    {
        return (self::RANK[$a] ?? 0) > (self::RANK[$b] ?? 0);
    }

    /**
     * A stored hold as the resolver wants it.
     *
     * @return array{reason_code: string, level: string, deferred_until: ?string, expires_at: ?string}
     */
    public static function holdRow(\stdClass $h): array
    {
        return [
            'reason_code' => (string) $h->reason_code, 'level' => (string) $h->level,
            'deferred_until' => $h->deferred_until === null ? null : (string) $h->deferred_until, 'expires_at' => $h->expires_at === null ? null : (string) $h->expires_at,
        ];
    }

    private function at(string $utc): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('Y-m-d H:i:s', $utc, 'UTC') ?: throw new \InvalidArgumentException("Bad time {$utc}.");
    }

    private function earlier(?CarbonImmutable $a, CarbonImmutable $b): CarbonImmutable
    {
        return $a === null || $b < $a ? $b : $a;
    }
}
