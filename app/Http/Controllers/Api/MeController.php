<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Permissions\PermissionResolver;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MeController extends Controller
{
    public function __invoke(Request $request, PermissionResolver $resolver): JsonResponse
    {
        $user = $request->user();
        $id = (int) $user?->getAuthIdentifier();

        return response()->json(['data' => [
            'name' => $user?->name,
            'email' => $user?->email,
            'phone' => $user?->getAttribute('phone'),
            'roles' => $resolver->roleCodes($id),
            'abilities' => ['can_manage_users' => $resolver->check($id, 'users.manage', readOnly: true)->allowed()],
        ]]);
    }
}
