<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Permissions\Authorizer;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class AuditController extends Controller
{
    public function index(Request $request, Authorizer $authorizer): Response
    {
        $authorizer->ensure((int) $request->user()?->getAuthIdentifier(), 'audit.view', readOnly: true);

        return Inertia::render('admin/Audit', [
            'logs' => DB::connection('tenant')->table('audit_logs')->leftJoin('users', 'users.id', '=', 'audit_logs.user_id')
                ->orderByDesc('audit_logs.id')->limit(100)
                ->get(['audit_logs.id', 'audit_logs.action', 'audit_logs.result', 'audit_logs.reason', 'audit_logs.via', 'audit_logs.ip', 'audit_logs.created_at', 'users.name as user'])->all(),
        ]);
    }
}
