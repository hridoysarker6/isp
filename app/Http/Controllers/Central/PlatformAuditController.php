<?php

declare(strict_types=1);

namespace App\Http\Controllers\Central;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Everything our own staff did to ISPs, newest first. */
class PlatformAuditController extends Controller
{
    public function index(Request $request): Response
    {
        abort_unless($request->user('platform')?->can('platform.audit') === true, 403);
        $q = DB::connection('central')->table('platform_audit_logs')
            ->leftJoin('platform_users', 'platform_users.id', '=', 'platform_audit_logs.platform_user_id')
            ->leftJoin('tenants', 'tenants.id', '=', 'platform_audit_logs.tenant_id')
            ->when($request->query('result') === 'denied', fn ($b) => $b->where('platform_audit_logs.result', 'denied'))
            ->when(is_string($request->query('action')) && $request->query('action') !== '', fn ($b) => $b->where('platform_audit_logs.action', 'like', '%'.addcslashes((string) $request->query('action'), '%_\\').'%'))
            ->orderByDesc('platform_audit_logs.id');

        return Inertia::render('central/Audit', [
            'rows' => $q->paginate(50, ['platform_audit_logs.id', 'platform_audit_logs.action', 'platform_audit_logs.result', 'platform_audit_logs.ip', 'platform_audit_logs.meta', 'platform_audit_logs.created_at', 'platform_users.name as who', 'tenants.name as tenant'])->withQueryString(),
            'filters' => ['action' => (string) $request->query('action', ''), 'result' => (string) $request->query('result', '')],
        ]);
    }
}
