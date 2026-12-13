<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Auth\UserAdministration;
use App\Domain\Permissions\RoleAdministration;
use App\Http\Controllers\Controller;
use App\Rules\BangladeshMobile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class UserController extends Controller
{
    public function __construct(private readonly UserAdministration $users, private readonly RoleAdministration $roles) {}

    public function index(Request $request): Response
    {
        $actor = (int) $request->user()?->getAuthIdentifier();

        return Inertia::render('admin/Users', ['users' => $this->users->list($actor), 'options' => $this->users->options($actor)]);
    }

    public function assignRole(Request $request, int $user): RedirectResponse
    {
        $d = $request->validate([
            'role' => ['required', 'string', 'max:40'],
            'scope_type' => ['required', Rule::in(['all', 'branch', 'zone', 'pop'])],
            'scope_id' => ['nullable', 'integer', 'min:1', 'required_unless:scope_type,all'],
        ]);
        $scope = $d['scope_type'] === 'all' ? ['type' => 'all'] : ['type' => $d['scope_type'], 'id' => (int) $d['scope_id']];
        $this->roles->assignRole((int) $request->user()?->getAuthIdentifier(), $user, $d['role'], [$scope]);

        return back();
    }

    public function revokeRole(Request $request, int $user, string $role): RedirectResponse
    {
        $this->roles->revokeRole((int) $request->user()?->getAuthIdentifier(), $user, $role);

        return back();
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'string', 'max:20', new BangladeshMobile],
            'email' => ['nullable', 'email:rfc', 'max:190'],
            'role' => ['required', 'string', 'max:40'],
            'password' => ['required', Password::defaults()],
        ]);
        $this->users->create((int) $request->user()?->getAuthIdentifier(), $data['name'], $data['email'] ?? null, $data['role'], $data['password'], $data['phone']);

        return back();
    }

    public function phone(Request $request, int $user): RedirectResponse
    {
        $data = $request->validate(['phone' => ['required', 'string', 'max:20', new BangladeshMobile]]);
        $this->users->setPhone((int) $request->user()?->getAuthIdentifier(), $user, $data['phone']);

        return back();
    }

    public function status(Request $request, int $user): RedirectResponse
    {
        $data = $request->validate(['active' => ['required', 'boolean']]);
        $this->users->setStatus((int) $request->user()?->getAuthIdentifier(), $user, (bool) $data['active']);

        return back();
    }

    public function resetPassword(Request $request, int $user): RedirectResponse
    {
        $data = $request->validate(['password' => ['required', Password::defaults()]]);
        $this->users->resetPassword((int) $request->user()?->getAuthIdentifier(), $user, $data['password']);

        return back();
    }
}
