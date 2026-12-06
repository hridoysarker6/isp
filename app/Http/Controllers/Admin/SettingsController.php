<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Settings\SettingsAdmin;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SettingsController extends Controller
{
    public function __construct(private readonly SettingsAdmin $settings) {}

    public function index(Request $request): Response
    {
        return Inertia::render('admin/Settings', ['groups' => $this->settings->overview($this->actor($request)), 'presets' => $this->settings->presetNames()]);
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
