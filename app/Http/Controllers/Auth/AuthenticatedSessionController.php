<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Domain\Auth\Http\EnsureSessionIsValid;
use App\Domain\Auth\LoginFailed;
use App\Domain\Auth\LoginService;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AuthenticatedSessionController extends Controller
{
    public function create(Request $request, TenantContext $context): Response
    {
        return Inertia::render('auth/Login', [
            'status' => $request->session()->get('status'),
            'tenantName' => $context->current()->slug,
        ]);
    }

    public function store(LoginRequest $request, LoginService $login, TenantContext $context): RedirectResponse
    {
        try {
            $user = $login->attempt((string) $request->input('email'), (string) $request->input('password'), (string) $request->ip());
        } catch (LoginFailed $e) {
            throw ValidationException::withMessages(['email' => $e->getMessage()]);
        }

        Auth::guard('web')->login($user, $request->boolean('remember'));
        $request->session()->regenerate();
        $request->session()->put(EnsureSessionIsValid::SESSION_TENANT, $context->current()->uuid);

        return redirect()->intended(route('dashboard', absolute: false));
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
