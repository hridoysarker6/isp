<?php

declare(strict_types=1);

namespace App\Http\Controllers\Central;

use App\Domain\Platform\PlatformAudit;
use App\Domain\Platform\PlatformGate;
use App\Domain\Platform\PlatformUser;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Our own staff: who can sign in to this admin and what each may do. Only owners come here. Nobody is deleted
 * (the audit log points at them); a person who leaves is switched off. An owner can never lock the last owner out.
 */
class StaffController extends Controller
{
    public function index(Request $request): Response
    {
        $this->allow($request);

        return Inertia::render('central/Staff', [
            'staff' => PlatformUser::query()->orderBy('name')->get()->map(fn (PlatformUser $u): array => [
                'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'role' => $u->role, 'status' => $u->status,
                'last_login_at' => $u->last_login_at?->format('Y-m-d H:i'), 'is_me' => $u->id === (int) $request->user('platform')?->getAuthIdentifier(),
            ])->all(),
            'roles' => collect(PlatformGate::ROLES)->map(fn (string $r): array => ['value' => $r, 'can' => PlatformGate::permissionsFor($r)])->all(),
        ]);
    }

    public function store(Request $request, PlatformAudit $audit): RedirectResponse
    {
        $this->allow($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:190', Rule::unique('central.platform_users', 'email')],
            'role' => ['required', Rule::in(PlatformGate::ROLES)],
            'password' => ['required', 'string', Password::defaults()],
        ]);
        $user = PlatformUser::query()->create(['name' => $data['name'], 'email' => mb_strtolower($data['email']), 'role' => $data['role'], 'password' => $data['password'], 'status' => 'active']);
        $audit->record((int) $request->user('platform')?->getAuthIdentifier(), 'platform.staff_create', 'allowed', meta: ['user' => $user->id, 'role' => $user->role], ip: $request->ip());

        return back();
    }

    public function update(Request $request, PlatformAudit $audit, int $user): RedirectResponse
    {
        $this->allow($request);
        $target = PlatformUser::query()->findOrFail($user);
        $me = (int) $request->user('platform')?->getAuthIdentifier();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'role' => ['required', Rule::in(PlatformGate::ROLES)],
            'status' => ['required', Rule::in(['active', 'disabled'])],
        ]);

        if ($target->id === $me && ($data['role'] !== $target->role || $data['status'] !== $target->status)) {
            throw ValidationException::withMessages(['role' => 'You cannot change your own role or switch yourself off. Ask another owner.']);
        }
        $staysOwner = $data['role'] === 'owner' && $data['status'] === 'active';
        if ($target->role === 'owner' && $target->status === 'active' && ! $staysOwner
            && PlatformUser::query()->where('role', 'owner')->where('status', 'active')->whereKeyNot($target->id)->doesntExist()) {
            throw ValidationException::withMessages(['role' => 'There must always be one active owner.']);
        }

        $changed = array_keys(array_filter(['role' => $data['role'] !== $target->role, 'status' => $data['status'] !== $target->status, 'name' => $data['name'] !== $target->name]));
        $target->forceFill($data)->save();
        $audit->record($me, 'platform.staff_update', 'allowed', meta: ['user' => $target->id, 'changed' => $changed, 'role' => $target->role, 'status' => $target->status], ip: $request->ip());

        return back();
    }

    /** Sets a new password for someone who forgot theirs. The old one stops working at once. */
    public function password(Request $request, PlatformAudit $audit, int $user): RedirectResponse
    {
        $this->allow($request);
        $target = PlatformUser::query()->findOrFail($user);
        $data = $request->validate(['password' => ['required', 'string', Password::defaults()]]);
        $target->forceFill(['password' => $data['password'], 'remember_token' => null])->save();
        $audit->record((int) $request->user('platform')?->getAuthIdentifier(), 'platform.staff_password_reset', 'allowed', meta: ['user' => $target->id], ip: $request->ip());

        return back();
    }

    private function allow(Request $request): void
    {
        abort_unless($request->user('platform')?->can('staff.manage') === true, 403);
    }
}
