<?php

declare(strict_types=1);

namespace App\Domain\Auth;

use App\Domain\Core\PhoneNumber;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Settings\SettingsResolver;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\Hash;
use Psr\Clock\ClockInterface;

/**
 * Checks mobile number (or email) + password for the current tenant. Lockout is per identifier (also for unknown
 * ones, so locking reveals nothing) and per IP. Two-factor comes later and plugs in here.
 */
final class LoginService
{
    private const IP_MAX = 30;

    private const IP_DECAY = 60;

    public function __construct(
        private readonly LoginThrottle $throttle,
        private readonly SettingsResolver $settings,
        private readonly AuditLogger $audit,
        private readonly TenantContext $context,
        private readonly ClockInterface $clock,
    ) {}

    public function attempt(string $identifier, string $password, string $ip): TenantUser
    {
        // anything with an @ is an email; otherwise it is a mobile number, however it was typed
        $column = str_contains($identifier, '@') ? 'email' : 'phone';
        $email = $column === 'email' ? mb_strtolower(trim($identifier)) : (PhoneNumber::normalize($identifier) ?? trim($identifier));
        $uuid = $this->context->current()->uuid;
        $emailKey = "login:{$uuid}:".hash('sha256', $email);
        $ipKey = "login-ip:{$uuid}:{$ip}";
        $max = $this->settings->int('security.login.max_attempts');
        $decay = $this->settings->int('security.login.lock_minutes') * 60;

        $wait = max($this->throttle->lockedFor($emailKey), $this->throttle->lockedFor($ipKey));
        if ($wait > 0) {
            $this->audit->record(null, 'auth.login', 'denied', via: 'web', reason: 'locked', meta: ['email_hash' => hash('sha256', $email)], ip: $ip);
            throw LoginFailed::locked($wait);
        }

        $user = TenantUser::query()->where($column, $email)->first();
        // Always run one hash check, so response time does not tell whether the account exists.
        $matches = Hash::check($password, $user->password ?? self::dummyHash());

        if ($user === null || ! $matches || ! $user->isActive()) {
            $this->throttle->hit($emailKey, $max, $decay);
            $this->throttle->hit($ipKey, self::IP_MAX, self::IP_DECAY);
            $this->audit->record($user?->id, 'auth.login', 'denied', via: 'web', reason: $user === null ? 'unknown_user' : ($matches ? 'disabled' : 'bad_password'), meta: ['email_hash' => hash('sha256', $email)], ip: $ip);
            throw LoginFailed::invalid();
        }

        $this->throttle->clear($emailKey);
        if (Hash::needsRehash($user->password)) {
            $user->password = $password;
        }
        $user->forceFill(['last_login_at' => $this->clock->now(), 'last_active_at' => $this->clock->now()])->save();
        $this->audit->record($user->id, 'auth.login', 'allowed', 'user', $user->id, via: 'web', ip: $ip);

        return $user;
    }

    private static function dummyHash(): string
    {
        static $hash = null;

        return $hash ??= Hash::make('not-a-real-password');
    }
}
