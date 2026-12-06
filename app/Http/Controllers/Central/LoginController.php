<?php

declare(strict_types=1);

namespace App\Http\Controllers\Central;

use App\Domain\Platform\PlatformAudit;
use App\Domain\Platform\PlatformUser;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Sign-in for our own staff on the central host. Same lockout idea as the ISP login; no "remember me". */
class LoginController extends Controller
{
    private const MAX = 5;

    private const DECAY = 900;

    public function create(): Response
    {
        return Inertia::render('central/Login');
    }

    public function store(Request $request, PlatformAudit $audit): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string']]);
        $email = mb_strtolower($data['email']);
        $key = 'platform-login:'.hash('sha256', $email).'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, self::MAX)) {
            $audit->record(null, 'platform.login', 'denied', meta: ['reason' => 'locked'], ip: $request->ip());
            throw ValidationException::withMessages(['email' => 'Too many failed attempts. Try again later.']);
        }

        $user = PlatformUser::query()->where('email', $email)->first();
        $matches = Hash::check($data['password'], $user->password ?? Hash::make('not-a-real-password'));
        if ($user === null || ! $matches || $user->status !== 'active') {
            RateLimiter::hit($key, self::DECAY);
            $audit->record($user?->id, 'platform.login', 'denied', meta: ['reason' => $user === null ? 'unknown_user' : 'bad_password'], ip: $request->ip());
            throw ValidationException::withMessages(['email' => 'These credentials do not match our records.']);
        }

        RateLimiter::clear($key);
        Auth::guard('platform')->login($user);
        $request->session()->regenerate();
        $user->forceFill(['last_login_at' => now()])->saveQuietly();
        $audit->record($user->id, 'platform.login', 'allowed', ip: $request->ip());

        return redirect()->intended('/dashboard');
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('platform')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login');
    }
}
