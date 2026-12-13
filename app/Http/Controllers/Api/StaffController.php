<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Api\Cursor;
use App\Domain\Permissions\Authorizer;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StaffController extends Controller
{
    public function __invoke(Request $request, Authorizer $authorizer): JsonResponse
    {
        $authorizer->ensure((int) $request->user()?->getAuthIdentifier(), 'users.manage', readOnly: true, via: 'api');

        $page = Cursor::page(DB::connection('tenant')->table('users')->select(['id', 'name', 'email', 'phone', 'status']), $request);

        return response()->json(['data' => array_map(fn (object $u): array => [
            'name' => $u->name, 'email' => $u->email, 'phone' => $u->phone, 'status' => $u->status,
        ], $page['data']), 'meta' => $page['meta']]);
    }
}
