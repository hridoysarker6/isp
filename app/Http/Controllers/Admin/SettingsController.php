<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\OperatingMode\OperatingModeService;
use App\Domain\Permissions\PermissionResolver;
use App\Domain\Settings\SettingsAdmin;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class SettingsController extends Controller
{
    public function __construct(private readonly SettingsAdmin $settings) {}

    public function index(Request $request, TenantContext $context, PermissionResolver $permissions): Response
    {
        return Inertia::render('admin/Settings', [
            'groups' => $this->settings->overview($this->actor($request)), 'presets' => $this->settings->presetNames(),
            'mode' => $context->current()->operatingMode,
            // step-up is asked when the button is pressed, so only the role itself is checked here
            'canChangeMode' => $permissions->check($this->actor($request), 'settings.security', null, null, true)->allowed(),
        ]);
    }

    /** Shadow: nothing leaves the system. Live: SMS are sent and routers are changed. */
    public function mode(Request $request, OperatingModeService $modes): RedirectResponse
    {
        $d = $request->validate(['mode' => ['required', Rule::in(['shadow', 'live'])]]);
        $modes->set($this->actor($request), (string) $d['mode']);

        return back()->with('status', $d['mode'] === 'live' ? 'The system is now live.' : 'Back in shadow mode. Nothing will be sent.');
    }

    public function update(Request $request): RedirectResponse
    {
        $d = $request->validate(['key' => ['required', 'string', 'max:80'], 'value' => ['present']]);
        $this->settings->change($this->actor($request), $d['key'], $d['value']);

        return back();
    }

    public function preset(Request $request): RedirectResponse
    {
        $d = $request->validate(['preset' => ['required', 'string', 'max:40']]);
        $this->settings->applyPreset($this->actor($request), $d['preset']);

        return back();
    }

    private function actor(Request $request): int
    {
        return (int) $request->user()?->getAuthIdentifier();
    }
}
