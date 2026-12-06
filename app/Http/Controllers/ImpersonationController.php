<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Auth\Http\EnsureSessionIsValid;
use App\Domain\Auth\TenantUser;
use App\Domain\Platform\Http\ImpersonationGuard;
use App\Domain\Platform\ImpersonationService;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Tenant-host side of "view as the ISP": redeem a one-time link, and leave again. */
class ImpersonationController extends Controller
{
    public function enter(Request $request, ImpersonationService $service, TenantContext $context, string $token): RedirectResponse
    {
        $grant = $service->redeem($token);
        $user = TenantUser::query()->findOrFail($grant['user_id']);

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->put(EnsureSessionIsValid::SESSION_TENANT, $context->current()->uuid);
        $request->session()->put(ImpersonationGuard::SESSION_KEY, ['log_id' => $grant['log_id'], 'expires_at' => $grant['expires_at']]);

        return redirect()->route('dashboard');
    }

    public function stop(Request $request, ImpersonationService $service): RedirectResponse
    {
        $state = $request->session()->get(ImpersonationGuard::SESSION_KEY);
        if (is_array($state)) {
            $service->end((int) $state['log_id'], (int) Auth::guard('web')->id());
        }
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
