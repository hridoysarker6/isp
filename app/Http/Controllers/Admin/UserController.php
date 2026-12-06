<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Auth\UserAdministration;
use App\Domain\Permissions\PermissionMatrix;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class UserController extends Controller
{
    public function __construct(private readonly UserAdministration $users) {}

    public function index(Request $request): Response
    {
        $actor = (int) $request->user()?->getAuthIdentifier();

        return Inertia::render('admin/Users', [
            'users' => $this->users->list($actor),
            'roles' => DB::connection('tenant')->table('roles')->whereIn('code', PermissionMatrix::ROLES)->orderByDesc('rank')->get(['code', 'name'])->all(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:190'],
            'role' => ['required', Rule::in(PermissionMatrix::ROLES)],
            'password' => ['required', Password::defaults()],
        ]);
        $this->users->create((int) $request->user()?->getAuthIdentifier(), $data['name'], $data['email'], $data['role'], $data['password']);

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
