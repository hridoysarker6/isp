<?php

declare(strict_types=1);

namespace App\Http\Controllers\Collector;

use App\Domain\Auth\Devices;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Where a collector's phone asks to be added and waits to be approved. */
class DeviceController extends Controller
{
    public function __construct(private readonly Devices $devices) {}

    public function show(Request $request): Response|RedirectResponse
    {
        $user = $request->user();
        abort_unless($user !== null && $user->can('collector.use'), 403);
        $device = $this->devices->find((int) $user->getAuthIdentifier(), Devices::secretOf($request));
        if ($device?->status === 'approved') {
            return redirect()->route('collector.home');
        }

        return Inertia::render('collector/Device', ['state' => $device === null ? 'none' : (string) $device->status, 'label' => $device?->label]);
    }

    public function request(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user !== null && $user->can('collector.use'), 403);
        $d = $request->validate(['label' => ['required', 'string', 'max:80']]);
        $secret = $this->devices->request((int) $user->getAuthIdentifier(), $d['label'], $request->userAgent());

        // httpOnly, a year: the page's own scripts never see it; clearing the browser's data makes this a new phone to approve again.
        return redirect()->route('collector.device')->withCookie(cookie(Devices::COOKIE, $secret, 60 * 24 * 365, '/', null, $request->isSecure(), true, false, 'lax'));
    }
}
