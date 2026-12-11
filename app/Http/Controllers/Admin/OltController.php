<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Network\Olts;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class OltController extends Controller
{
    use ResolvesActor;

    public function __construct(private readonly Olts $olts) {}

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);
        $filter = (string) $request->query('filter', 'all');
        $olt = (int) $request->query('olt', 0);

        return Inertia::render('admin/Olts', [
            'olts' => $this->olts->list($actor),
            'onus' => $this->olts->onus($actor, $olt > 0 ? $olt : null, in_array($filter, Olts::FILTERS, true) ? $filter : 'all', (string) $request->query('q', '')),
            'pops' => DB::connection('tenant')->table('pops')->where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($r): array => (array) $r)->all(),
            'filters' => ['filter' => $filter, 'olt' => $olt, 'q' => (string) $request->query('q', '')],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'name' => ['required', 'string', 'max:80'], 'vendor' => ['nullable', 'string', 'max:40'], 'host' => ['required', 'string', 'max:64'], 'port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'community' => ['required', 'string', 'max:120'], 'pop_id' => ['nullable', 'integer'],
            'oid_serial' => ['required', 'string', 'max:120'], 'oid_status' => ['required', 'string', 'max:120'], 'oid_rx' => ['required', 'string', 'max:120'], 'oid_name' => ['nullable', 'string', 'max:120'],
            'online_value' => ['nullable', 'integer'], 'rx_divisor' => ['nullable', 'integer', 'min:1', 'max:100000'], 'weak_dbm' => ['nullable', 'numeric', 'min:-45', 'max:0'],
        ]);
        $this->olts->create($this->actor($request), $d);

        return back()->with('status', 'The OLT is added. Press “Read now” to fetch its ONUs.');
    }

    public function poll(Request $request, int $olt): RedirectResponse
    {
        $r = $this->olts->pollNow($this->actor($request), $olt);

        return isset($r['error'])
            ? back()->withErrors(['olt' => 'Could not read the OLT: '.$r['error']])
            : back()->with('status', "Read {$r['onus']} ONUs: {$r['online']} online, {$r['offline']} offline, {$r['weak']} weak.");
    }

    public function active(Request $request, int $olt): RedirectResponse
    {
        $d = $request->validate(['active' => ['required', 'boolean']]);
        $this->olts->setActive($this->actor($request), $olt, (bool) $d['active']);

        return back();
    }

    public function community(Request $request, int $olt): RedirectResponse
    {
        $d = $request->validate(['community' => ['required', 'string', 'max:120']]);
        $this->olts->changeCommunity($this->actor($request), $olt, $d['community']);

        return back()->with('status', 'The SNMP community is changed.');
    }
}
