<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Auth\Devices;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DeviceController extends Controller
{
    use ResolvesActor;

    public function __construct(private readonly Devices $devices) {}

    public function index(Request $request): Response
    {
        return Inertia::render('admin/Devices', ['devices' => $this->devices->list($this->actor($request))]);
    }

    public function approve(Request $request, int $device): RedirectResponse
    {
        $this->devices->approve($this->actor($request), $device);

        return back()->with('status', 'Phone approved.');
    }

    public function revoke(Request $request, int $device): RedirectResponse
    {
        $this->devices->revoke($this->actor($request), $device);

        return back()->with('status', 'Phone turned off.');
    }
}
