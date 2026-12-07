<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Approvals\ApprovalDesk;
use App\Domain\Service\PackageChanges;
use App\Domain\Service\ServiceActions;
use App\Domain\Service\ServiceViews;
use App\Domain\Service\SuspensionSweep;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ServiceController extends Controller
{
    use ResolvesActor;

    public function __construct(
        private readonly ServiceViews $views,
        private readonly ServiceActions $actions,
        private readonly SuspensionSweep $sweep,
        private readonly PackageChanges $packages,
    ) {}

    public function index(Request $request): Response
    {
        return Inertia::render('admin/Service', ['overview' => $this->views->overview($this->actor($request))]);
    }

    /** "What would run today", without running it. */
    public function dryRun(Request $request): RedirectResponse
    {
        $d = $request->validate(['kind' => ['required', Rule::in(['due', 'expiry'])]]);
        $this->views->overview($this->actor($request)); // same permission as the page
        $r = $this->sweep->run($d['kind'], dryRun: true);

        return back()->with('status', "Dry run ({$d['kind']}): {$r['candidates']} would be limited, status {$r['status']}. Nothing was changed.");
    }

    public function approve(Request $request, int $run): RedirectResponse
    {
        $r = $this->sweep->approve($this->actor($request), $run);

        return back()->with('status', "Approved: {$r['executed']} connection(s) limited.");
    }

    public function cancel(Request $request, int $run): RedirectResponse
    {
        $this->sweep->cancel($this->actor($request), $run);

        return back()->with('status', 'Run cancelled. Nobody was limited.');
    }

    public function openOutage(Request $request): RedirectResponse
    {
        $d = $request->validate(['title' => ['required', 'string', 'max:160']]);
        $this->actions->openOutage($this->actor($request), $d['title']);

        return back()->with('status', 'Outage opened. Nobody is limited for unpaid bills while it is open.');
    }

    public function closeOutage(Request $request, int $outage): RedirectResponse
    {
        $this->actions->closeOutage($this->actor($request), $outage);

        return back()->with('status', 'Outage closed.');
    }

    public function revokeExemption(Request $request, int $exemption): RedirectResponse
    {
        $this->actions->revokeExemption($this->actor($request), $exemption);

        return back()->with('status', 'Exemption removed.');
    }

    public function cancelPromise(Request $request, int $promise): RedirectResponse
    {
        $this->actions->cancelPromise($this->actor($request), $promise);

        return back()->with('status', 'Promise cancelled.');
    }

    // ---- one connection -------------------------------------------------------------------------------

    public function promise(Request $request, int $connection): RedirectResponse
    {
        $d = $request->validate(['until' => ['required', 'date_format:Y-m-d'], 'note' => ['nullable', 'string', 'max:255']]);
        $sent = app(ApprovalDesk::class)->promise($this->actor($request), $connection, $d['until'], $d['note'] ?? null);

        return back()->with('status', $sent ? 'This is more than your limit, so it was sent for approval.' : 'Promise saved. The line stays on until then.');
    }

    public function exempt(Request $request, int $connection): RedirectResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'max:255'], 'expires_on' => ['required', 'date_format:Y-m-d'], 'mode' => ['nullable', Rule::in(['skip', 'notify_only'])]]);
        $this->actions->exempt($this->actor($request), $connection, $d['reason'], $d['expires_on'], $d['mode'] ?? 'skip');

        return back()->with('status', 'Exemption saved.');
    }

    public function block(Request $request, int $connection): RedirectResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'max:255'], 'level' => ['required', Rule::in(['restricted', 'disabled'])], 'until' => ['nullable', 'date_format:Y-m-d']]);
        $this->actions->block($this->actor($request), $connection, $d['reason'], $d['level'], $d['until'] ?? null);

        return back()->with('status', 'Connection blocked.');
    }

    public function unblock(Request $request, int $connection): RedirectResponse
    {
        $this->actions->unblock($this->actor($request), $connection);

        return back()->with('status', 'Block removed.');
    }

    public function pause(Request $request, int $connection): RedirectResponse
    {
        $d = $request->validate(['until' => ['required', 'date_format:Y-m-d'], 'note' => ['nullable', 'string', 'max:255']]);
        $this->actions->pause($this->actor($request), $connection, $d['until'], $d['note'] ?? null);

        return back()->with('status', 'Connection paused.');
    }

    public function resume(Request $request, int $connection): RedirectResponse
    {
        $this->actions->resume($this->actor($request), $connection);

        return back()->with('status', 'Connection resumed.');
    }

    public function forceSync(Request $request, int $connection): RedirectResponse
    {
        $this->actions->forceSync($this->actor($request), $connection);

        return back()->with('status', 'Sync queued. The router will be put in line with the system.');
    }

    public function packageQuote(Request $request, int $connection): JsonResponse
    {
        $d = $request->validate(['package_id' => ['required', 'integer'], 'mode' => ['required', Rule::in(['immediate', 'next_cycle'])]]);

        return response()->json($this->packages->quote($this->actor($request), $connection, (int) $d['package_id'], $d['mode']));
    }

    public function packageChange(Request $request, int $connection): RedirectResponse
    {
        $d = $request->validate(['package_id' => ['required', 'integer'], 'mode' => ['required', Rule::in(['immediate', 'next_cycle'])]]);
        $r = $this->packages->change($this->actor($request), $connection, (int) $d['package_id'], $d['mode']);

        return back()->with('status', "Package change saved ({$r['effective_on']}).");
    }

    public function cancelPackageChange(Request $request, int $change): RedirectResponse
    {
        $this->packages->cancelScheduled($this->actor($request), $change);

        return back()->with('status', 'Scheduled package change cancelled.');
    }
}
