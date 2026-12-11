<?php

declare(strict_types=1);

namespace App\Http\Controllers\Core;

use App\Domain\Core\OrgStructure;
use App\Domain\Core\TargetsAndDiscounts;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class TargetController extends Controller
{
    public function __construct(private readonly TargetsAndDiscounts $targets, private readonly OrgStructure $org) {}

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);
        $period = $request->string('period')->toString() ?: date('Y-m');

        return Inertia::render('admin/Targets', [
            'period' => $period,
            'targets' => $this->targets->progress($actor, $period),
            'history' => $this->targets->history($actor, $period),
            'plans' => $this->targets->plans($actor),
            'branches' => array_map(fn (array $b): array => ['id' => $b['id'], 'name' => $b['name']], $this->org->tree($actor)),
            'metrics' => TargetsAndDiscounts::METRICS,
        ]);
    }

    public function setTarget(Request $request): RedirectResponse
    {
        $d = $request->validate(['period' => ['required', 'string', 'size:7'], 'branch_id' => ['required', 'integer', 'min:0'], 'metric' => ['required', Rule::in(TargetsAndDiscounts::METRICS)], 'value' => ['required', 'integer', 'min:0']]);
        $this->targets->setTarget($this->actor($request), $d['period'], (int) $d['branch_id'], $d['metric'], (int) $d['value']);

        return back();
    }

    public function createPlan(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'code' => ['required', 'string', 'max:30'], 'name' => ['required', 'string', 'max:100'], 'type' => ['required', Rule::in(['percent', 'fixed'])],
            'value' => ['required', 'integer', 'min:1'], 'months' => ['nullable', 'integer', 'min:1'], 'needs_approval' => ['boolean'],
        ]);
        $this->targets->createPlan($this->actor($request), $d['code'], $d['name'], $d['type'], (int) $d['value'], isset($d['months']) ? (int) $d['months'] : null, (bool) ($d['needs_approval'] ?? false));

        return back();
    }

    public function planStatus(Request $request, int $plan): RedirectResponse
    {
        $d = $request->validate(['active' => ['required', 'boolean']]);
        $this->targets->setPlanActive($this->actor($request), $plan, (bool) $d['active']);

        return back();
    }

    private function actor(Request $request): int
    {
        return (int) $request->user()?->getAuthIdentifier();
    }
}
