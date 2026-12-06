<?php

declare(strict_types=1);

namespace App\Http\Controllers\Core;

use App\Domain\Core\Packages;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class PackageController extends Controller
{
    public function __construct(private readonly Packages $packages) {}

    public function index(Request $request): Response
    {
        return Inertia::render('admin/Packages', ['packages' => $this->packages->list($this->actor($request)), 'types' => Packages::TYPES]);
    }

    public function store(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'code' => ['required', 'string', 'max:30', 'regex:/^[A-Za-z0-9_-]+$/'],
            'name' => ['required', 'string', 'max:100'],
            'type' => ['required', Rule::in(Packages::TYPES)],
            'speed_down_mbps' => ['required', 'numeric', 'min:0.1', 'max:100000'],
            'speed_up_mbps' => ['required', 'numeric', 'min:0.1', 'max:100000'],
            'price_taka' => ['required', 'numeric', 'min:0', 'max:10000000'],
            'validity_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
        ]);
        $this->packages->create(
            $this->actor($request), $d['code'], $d['name'], $d['type'],
            (int) round($d['speed_down_mbps'] * 1000), (int) round($d['speed_up_mbps'] * 1000),
            (int) round($d['price_taka'] * 100), $d['validity_days'] ?? null,
        );

        return back();
    }

    public function price(Request $request, int $package): RedirectResponse
    {
        $d = $request->validate(['price_taka' => ['required', 'numeric', 'min:0', 'max:10000000'], 'effective_from' => ['required', 'date_format:Y-m-d']]);
        $this->packages->changePrice($this->actor($request), $package, (int) round($d['price_taka'] * 100), $d['effective_from']);

        return back();
    }

    public function status(Request $request, int $package): RedirectResponse
    {
        $d = $request->validate(['active' => ['required', 'boolean']]);
        $this->packages->setActive($this->actor($request), $package, (bool) $d['active']);

        return back();
    }

    private function actor(Request $request): int
    {
        return (int) $request->user()?->getAuthIdentifier();
    }
}
