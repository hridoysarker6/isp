<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\StepUp;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Re-checks the password so a sensitive action may follow for a short window (docs/13). */
class StepUpController extends Controller
{
    public function store(Request $request, StepUp $stepUp, AuditLogger $audit): RedirectResponse
    {
        $request->validate(['current_password' => ['required', 'current_password']]);
        $id = (int) $request->user()?->getAuthIdentifier();
        $stepUp->grant($id);
        $audit->record($id, 'auth.step_up', 'allowed', via: 'web', ip: $request->ip());

        return back();
    }
}
