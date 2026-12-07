<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Approvals\ApprovalDesk;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Open to every staff member: what is listed and who may decide is judged per request by the desk. */
class ApprovalController extends Controller
{
    use ResolvesActor;

    public function __construct(private readonly ApprovalDesk $desk) {}

    public function index(Request $request): Response
    {
        return Inertia::render('admin/Approvals', $this->desk->listFor($this->actor($request)));
    }

    public function approve(Request $request, string $approval): RedirectResponse
    {
        $d = $request->validate(['note' => ['required', 'string', 'max:255']]);
        $this->desk->approve($this->actor($request), $approval, $d['note']);

        return back()->with('status', 'Approved and done.');
    }

    public function reject(Request $request, string $approval): RedirectResponse
    {
        $d = $request->validate(['note' => ['required', 'string', 'max:255']]);
        $this->desk->reject($this->actor($request), $approval, $d['note']);

        return back()->with('status', 'Request refused.');
    }

    public function cancel(Request $request, string $approval): RedirectResponse
    {
        $this->desk->cancel($this->actor($request), $approval);

        return back()->with('status', 'Request taken back.');
    }
}
