<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Network\IpLog;
use App\Domain\Network\Routers;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ComplianceController extends Controller
{
    public function __construct(private readonly IpLog $log, private readonly Routers $routers) {}

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);

        return Inertia::render('admin/Compliance', [
            'mappings' => $this->log->mappings($actor),
            'routers' => array_map(fn (array $r): array => ['id' => $r['id'], 'name' => $r['name']], $this->routers->list($actor)),
            'result' => $request->session()->get('lookup'),
        ]);
    }

    public function lookup(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'ip' => ['required', 'ip'], 'port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'at' => ['required', 'date_format:Y-m-d H:i:s'], 'reason' => ['required', 'string', 'max:255'],
        ]);
        $rows = $this->log->lookup($this->actor($request), $d['ip'], isset($d['port']) ? (int) $d['port'] : null, $d['at'], $d['reason']);

        return back()->with('lookup', ['rows' => $rows, 'query' => $d]);
    }

    public function mapping(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'router_id' => ['required', 'integer'], 'private_ip' => ['required', 'string', 'max:45'], 'public_ip' => ['required', 'ip'],
            'port_start' => ['required', 'integer', 'min:1', 'max:65535'], 'port_end' => ['required', 'integer', 'min:1', 'max:65535'],
        ]);
        $this->log->addMapping($this->actor($request), (int) $d['router_id'], $d['private_ip'], $d['public_ip'], (int) $d['port_start'], (int) $d['port_end']);

        return back();
    }

    private function actor(Request $request): int
    {
        return (int) $request->user()?->getAuthIdentifier();
    }
}
