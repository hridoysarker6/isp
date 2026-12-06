<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Core\OrgStructure;
use App\Domain\Network\Discovery;
use App\Domain\Network\NetworkCommands;
use App\Domain\Network\NetworkSync;
use App\Domain\Network\Reconciler;
use App\Domain\Network\Routers;
use App\Domain\Network\RouterTunnels;
use App\Domain\Network\SessionMonitor;
use App\Domain\Network\Snapshots;
use App\Domain\Permissions\PermissionException;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class RouterController extends Controller
{
    public function __construct(
        private readonly Routers $routers,
        private readonly NetworkCommands $commands,
        private readonly OrgStructure $org,
        private readonly NetworkSync $sync,
        private readonly SessionMonitor $sessions,
        private readonly Discovery $discovery,
        private readonly Reconciler $reconciler,
        private readonly Snapshots $snapshots,
        private readonly RouterTunnels $tunnels,
    ) {}

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);

        return Inertia::render('admin/Routers', [
            'routers' => $this->routers->list($actor),
            'commands' => $this->commands->recent($actor),
            'types' => Routers::TYPES,
            'tree' => $this->org->tree($actor),
        ]);
    }

    public function show(Request $request, int $router): Response
    {
        $actor = $this->actor($request);
        $row = collect($this->routers->list($actor))->firstWhere('id', $router) ?? throw new PermissionException('Router not found.');

        return Inertia::render('admin/RouterShow', [
            'rt' => $row,
            'sessions' => $this->sessions->online($actor, $router),
            'findings' => collect($this->reconciler->findings($actor))->where('router_id', $router)->values()->all(),
            'snapshots' => $this->snapshots->list($actor, $router),
            'tunnel' => $this->tunnels->health($actor, $router),
            'script' => $request->session()->get('tunnel_script'),
            'discovery' => $request->session()->get('discovery'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'name' => ['required', 'string', 'max:80'], 'type' => ['required', Rule::in(Routers::TYPES)],
            'host' => ['required', 'string', 'max:120'], 'port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'use_ssl' => ['required', 'boolean'], 'connectivity' => ['required', Rule::in(Routers::CONNECTIVITY)],
            'pop_id' => ['nullable', 'integer'], 'api_user' => ['nullable', 'string', 'max:60'], 'api_password' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);
        $this->routers->create($this->actor($request), $d);

        return back();
    }

    public function test(Request $request, int $router): RedirectResponse
    {
        $r = $this->routers->testConnection($this->actor($request), $router);

        return back()->with('status', $r['ok'] ? "Connected (RouterOS {$r['version']})." : 'Could not connect: '.$r['error']);
    }

    public function credentials(Request $request, int $router): RedirectResponse
    {
        $d = $request->validate(['api_user' => ['required', 'string', 'max:60'], 'api_password' => ['required', 'string', 'max:120']]);
        $this->routers->rotateCredentials($this->actor($request), $router, $d['api_user'], $d['api_password']);

        return back();
    }

    public function mode(Request $request, int $router): RedirectResponse
    {
        $d = $request->validate(['mode' => ['required', Rule::in(['normal', 'shadow'])]]);
        $this->routers->setMode($this->actor($request), $router, $d['mode']);

        return back();
    }

    public function writeOwner(Request $request, int $router): RedirectResponse
    {
        $d = $request->validate(['owner' => ['required', Rule::in(['legacy', 'new'])]]);
        $this->routers->setWriteOwner($this->actor($request), $router, $d['owner']);

        return back();
    }

    public function syncProfiles(Request $request, int $router): RedirectResponse
    {
        $d = $request->validate(['pool' => ['nullable', 'string', 'max:60']]);
        $n = $this->sync->syncProfiles($this->actor($request), $router, ($d['pool'] ?? '') === '' ? null : $d['pool']);

        return back()->with('status', "{$n} profile command(s) queued.");
    }

    public function syncSecrets(Request $request, int $router): RedirectResponse
    {
        $n = $this->sync->syncSecrets($this->actor($request), $router);

        return back()->with('status', "{$n} secret command(s) queued.");
    }

    public function assign(Request $request, int $router): RedirectResponse
    {
        $d = $request->validate(['username' => ['required', 'string', 'max:60']]);
        $id = DB::connection('tenant')->table('connections')->where('pppoe_username', $d['username'])->value('id') ?? throw new PermissionException('No connection with that PPPoE username.');
        $this->sync->assignRouter($this->actor($request), (int) $id, $router);

        return back()->with('status', "{$d['username']} is now on this router.");
    }

    public function discover(Request $request, int $router): RedirectResponse
    {
        return back()->with('discovery', $this->discovery->scan($this->actor($request), $router));
    }

    public function reconcile(Request $request, int $router): RedirectResponse
    {
        $this->actor($request);
        $r = $this->reconciler->run($router);

        return back()->with('status', isset($r['error']) ? 'Could not check: '.$r['error'] : "Checked: {$r['open']} open finding(s), {$r['fixed']} fix(es) queued.");
    }

    public function adopt(Request $request, int $finding): RedirectResponse
    {
        $this->reconciler->adopt($this->actor($request), $finding);

        return back();
    }

    public function poll(Request $request, int $router): RedirectResponse
    {
        $this->sessions->online($this->actor($request));
        $r = $this->sessions->poll($router);

        return back()->with('status', isset($r['error']) ? 'Could not read sessions: '.$r['error'] : "{$r['online']} online ({$r['started']} new, {$r['ended']} gone).");
    }

    public function snapshot(Request $request, int $router): RedirectResponse
    {
        $this->snapshots->take($this->actor($request), $router);

        return back()->with('status', 'Snapshot saved.');
    }

    public function rollback(Request $request, int $router, int $snapshot): RedirectResponse
    {
        $n = $this->snapshots->rollback($this->actor($request), $router, $snapshot);

        return back()->with('status', "{$n} restore command(s) queued.");
    }

    public function tunnel(Request $request, int $router): RedirectResponse
    {
        $r = $this->tunnels->provision($this->actor($request), $router);

        return back()->with('tunnel_script', $r['script'])->with('status', __('Tunnel ready: :ip', ['ip' => $r['tunnel_ip']]));
    }

    public function cancelCommand(Request $request, int $command): RedirectResponse
    {
        $this->commands->cancel($this->actor($request), $command);

        return back();
    }

    private function actor(Request $request): int
    {
        return (int) $request->user()?->getAuthIdentifier();
    }
}
