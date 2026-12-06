<?php

declare(strict_types=1);

namespace App\Http\Controllers\Core;

use App\Domain\Core\OrgStructure;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class OrgController extends Controller
{
    public function __construct(private readonly OrgStructure $org) {}

    public function index(Request $request): Response
    {
        return Inertia::render('admin/Org', ['tree' => $this->org->tree($this->actor($request))]);
    }

    public function branch(Request $request): RedirectResponse
    {
        $d = $request->validate(['code' => ['required', 'string', 'max:20'], 'name' => ['required', 'string', 'max:100'], 'address' => ['nullable', 'string', 'max:255']]);
        $this->org->createBranch($this->actor($request), $d['code'], $d['name'], $d['address'] ?? null);

        return back();
    }

    public function zone(Request $request): RedirectResponse
    {
        $d = $request->validate(['branch_id' => ['required', 'integer'], 'code' => ['required', 'string', 'max:20'], 'name' => ['required', 'string', 'max:100']]);
        $this->org->createZone($this->actor($request), (int) $d['branch_id'], $d['code'], $d['name']);

        return back();
    }

    public function pop(Request $request): RedirectResponse
    {
        $d = $request->validate(['zone_id' => ['required', 'integer'], 'name' => ['required', 'string', 'max:100'], 'address' => ['nullable', 'string', 'max:255']]);
        $this->org->createPop($this->actor($request), (int) $d['zone_id'], $d['name'], $d['address'] ?? null);

        return back();
    }

    private function actor(Request $request): int
    {
        return (int) $request->user()?->getAuthIdentifier();
    }
}
