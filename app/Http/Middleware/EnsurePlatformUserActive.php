<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Platform\PlatformUser;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** A staff member switched off while signed in is signed out on their next click, not at their next login. */
final class EnsurePlatformUserActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('platform')->user();
        if ($user instanceof PlatformUser && $user->status !== 'active') {
            Auth::guard('platform')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect('/login');
        }

        return $next($request);
    }
}
