<?php

declare(strict_types=1);

namespace App\Domain\Platform\Http;

use App\Domain\Platform\ImpersonationReadOnly;
use App\Domain\Platform\ImpersonationService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;

/** While support staff are inside an ISP: read-only, and only until the time limit. */
final class ImpersonationGuard
{
    public const SESSION_KEY = 'impersonation';

    public function __construct(private readonly ClockInterface $clock, private readonly ImpersonationService $service) {}

    public function handle(Request $request, Closure $next): Response
    {
        /** @var array{log_id: int, expires_at: int, by: string}|null $state */
        $state = $request->hasSession() ? $request->session()->get(self::SESSION_KEY) : null;
        if ($state === null) {
            return $next($request);
        }

        if ($this->clock->now()->getTimestamp() > $state['expires_at']) {
            $this->service->end($state['log_id'], (int) Auth::guard('web')->id());
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login');
        }

        if (! $request->isMethodSafe() && ! $request->routeIs('impersonation.stop')) {
            throw new ImpersonationReadOnly;
        }

        return $next($request);
    }
}
