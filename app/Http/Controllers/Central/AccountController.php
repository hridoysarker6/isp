<?php

declare(strict_types=1);

namespace App\Http\Controllers\Central;

use App\Domain\Platform\PlatformAudit;
use App\Domain\Platform\PlatformUser;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** A staff member's own page: their name and their password. Open to every role. */
class AccountController extends Controller
{
    public function show(Request $request): Response
    {
        $u = $this->me($request);

        return Inertia::render('central/Account', ['me' => ['name' => $u->name, 'email' => $u->email, 'role' => $u->role, 'last_login_at' => $u->last_login_at?->format('Y-m-d H:i')]]);
    }

    public function profile(Request $request, PlatformAudit $audit): RedirectResponse
    {
        $u = $this->me($request);
        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
        $u->forceFill(['name' => $data['name']])->save();
        $audit->record($u->id, 'platform.profile_update', 'allowed', ip: $request->ip());

        return back();
    }

    public function password(Request $request, PlatformAudit $audit): RedirectResponse
    {
        $u = $this->me($request);
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed', Password::defaults()],
        ]);
        if (! Hash::check($data['current_password'], $u->password)) {
            $audit->record($u->id, 'platform.password_change', 'denied', meta: ['reason' => 'wrong_current'], ip: $request->ip());

            throw ValidationException::withMessages(['current_password' => 'That is not your current password.']);
        }
        if (Hash::check($data['password'], $u->password)) {
            throw ValidationException::withMessages(['password' => 'Choose a password you have not used on this account.']);
        }
        $u->forceFill(['password' => $data['password'], 'remember_token' => null])->save();
        $request->session()->regenerate();
        $audit->record($u->id, 'platform.password_change', 'allowed', ip: $request->ip());

        return back();
    }

    private function me(Request $request): PlatformUser
    {
        $u = $request->user('platform');
        assert($u instanceof PlatformUser);

        return $u;
    }
}
