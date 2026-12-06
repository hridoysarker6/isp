<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Domain\Auth\TenantUser;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class PasswordController extends Controller
{
    public function edit(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('settings/Password', [
            'status' => $request->session()->get('status'),
            'mustChange' => $user instanceof TenantUser && $user->must_change_password,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', Password::defaults(), 'confirmed', 'different:current_password'],
        ]);

        $user = $request->user();
        if (! $user instanceof TenantUser) {
            abort(403);
        }
        $user->forceFill(['password' => (string) $validated['password'], 'must_change_password' => false])->save();
        // Signs every other session of this user out and keeps this one valid.
        Auth::guard('web')->logoutOtherDevices((string) $validated['password']);

        return back();
    }
}
