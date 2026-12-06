<?php

declare(strict_types=1);

namespace App\Domain\Auth\Http;

use App\Domain\Auth\TenantUser;
use App\Domain\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * After "auth": the session must belong to this tenant, the user must still be active,
 * and a forced password change blocks everything else.
 */
final class EnsureSessionIsValid
{
    public const SESSION_TENANT = 'tenant_uuid';

    public function __construct(private readonly TenantContext $context, private readonly ClockInterface $clock) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof TenantUser) {
            return $next($request);
        }

        if ($request->session()->get(self::SESSION_TENANT) !== $this->context->current()->uuid || ! $user->isActive()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login');
        }

        if ($user->must_change_password && ! $request->routeIs('password.edit', 'password.update', 'logout')) {
            return redirect()->route('password.edit');
        }

        $now = $this->clock->now();
        if ($user->last_active_at === null || $user->last_active_at->getTimestamp() < $now->getTimestamp() - 300) {
            $user->forceFill(['last_active_at' => $now])->saveQuietly();
        }

        return $next($request);
    }
}
