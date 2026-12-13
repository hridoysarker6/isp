<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Auth\TenantUser;
use App\Domain\Permissions\PermissionResolver;
use App\Domain\Reports\Analytics;
use App\Domain\Reseller\ResellerPortal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Psr\Clock\ClockInterface;

class DashboardController extends Controller
{
    public function __invoke(Request $request, ClockInterface $clock, ResellerPortal $portal, PermissionResolver $resolver, Analytics $analytics): Response|RedirectResponse
    {
        if ($portal->membership((int) $request->user()?->getAuthIdentifier()) !== null) {
            return redirect()->route('reseller.portal');
        }

        if ($request->user()?->can('collector.use')) {
            return redirect()->route('collector.home');
        }

        // A technician (and nothing higher) lands on the field page with only their own tickets.
        $me = (int) $request->user()?->getAuthIdentifier();
        if (in_array('technician', $resolver->roleCodes($me), true) && $resolver->maxRank($me) <= 20) {
            return redirect()->route('technician.home');
        }

        $db = DB::connection('tenant');
        $can = fn (string $permission): bool => $resolver->check($me, $permission, readOnly: true)->allowed();

        return Inertia::render('Dashboard', [
            'overview' => $analytics->overview($me),
            'glance' => $analytics->glance($me),
            'network' => $can('routers.view') ? [
                'up' => $db->table('routers')->where('status', 'up')->count(),
                'down' => $db->table('routers')->where('status', 'down')->count(),
                'total' => $db->table('routers')->count(),
            ] : null,
            'unmatched' => $can('unmatched.view') ? $db->table('incoming_payments')->where('status', 'unmatched')->count() : null,
            'stats' => [
                'staff' => TenantUser::query()->where('status', 'active')->count(),
                'roles' => $db->table('roles')->count(),
                'events24h' => $db->table('audit_logs')->where('created_at', '>=', $clock->now()->modify('-24 hours')->format('Y-m-d H:i:s'))->count(),
                'pendingApprovals' => $db->table('approval_requests')->where('status', 'pending')->count(),
            ],
            'recent' => $db->table('audit_logs')->orderByDesc('id')->limit(8)->get(['action', 'result', 'created_at'])
                ->map(fn ($r): array => ['action' => $r->action, 'result' => $r->result, 'at' => $r->created_at])->all(),
        ]);
    }
}
