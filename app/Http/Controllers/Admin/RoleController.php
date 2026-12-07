<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Permissions\Grade;
use App\Domain\Permissions\PermissionMatrix;
use App\Domain\Permissions\RoleAdministration;
use App\Domain\Permissions\RoleCatalog;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class RoleController extends Controller
{
    public function __construct(private readonly RoleCatalog $catalog, private readonly RoleAdministration $roles) {}

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);
        $selected = (string) $request->query('role', 'owner');

        return Inertia::render('admin/Roles', ['roles' => $this->catalog->list($actor), 'role' => $this->catalog->show($actor, $selected)]);
    }

    public function clone(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'from' => ['required', 'string', 'max:40'],
            'code' => ['required', 'string', 'max:40', 'regex:/^[a-z][a-z0-9_]{1,38}$/'],
            'name' => ['required', 'string', 'max:80'],
        ]);
        $this->roles->cloneRole($this->actor($request), $d['from'], $d['code'], $d['name']);

        return redirect()->route('admin.roles', ['role' => $d['code']]);
    }

    public function permission(Request $request, string $role): RedirectResponse
    {
        $d = $request->validate(['permission' => ['required', 'string', 'max:80'], 'grade' => ['nullable', Rule::in(['full', 'limited', 'view'])]]);
        $actor = $this->actor($request);
        if (($d['grade'] ?? null) === null || $d['grade'] === '') {
            $this->roles->revokePermission($actor, $role, $d['permission']);
        } else {
            $this->roles->grantPermission($actor, $role, $d['permission'], Grade::from($d['grade']));
        }

        return back();
    }

    public function limit(Request $request, string $role): RedirectResponse
    {
        $d = $request->validate(['key' => ['required', Rule::in(array_values(PermissionMatrix::ENFORCED_LIMITS))], 'value' => ['required', 'integer', 'min:0']]);
        $this->roles->setLimit($this->actor($request), $role, $d['key'], (int) $d['value']);

        return back();
    }

    private function actor(Request $request): int
    {
        return (int) $request->user()?->getAuthIdentifier();
    }
}
