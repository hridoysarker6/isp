<?php

declare(strict_types=1);

namespace App\Domain\Network;

use App\Domain\Permissions\Authorizer;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The network as a tree: POP -> routers and OLTs -> ONUs, with the customers behind each.
 * Read only: it joins what the router, OLT and inventory pages already hold. Needs `olt.view`.
 */
final class NetworkDiagram
{
    /** Problem ONUs listed under one OLT; the counts always cover all of them. */
    private const PROBLEMS_SHOWN = 15;

    public function __construct(private readonly Authorizer $authorizer) {}

    /**
     * A POP with `id` null holds routers and OLTs that are not tied to any POP.
     *
     * @return array{pops: list<array<string, mixed>>, totals: array<string, int>}
     */
    public function build(int $actorId): array
    {
        $this->authorizer->ensure($actorId, 'olt.view', readOnly: true);
        $db = DB::connection('tenant');

        $routers = $db->table('routers')->orderBy('name')->get(['id', 'name', 'type', 'status', 'pop_id'])->groupBy(fn (stdClass $r): string => (string) ($r->pop_id ?? ''));
        $olts = $db->table('olts')->orderBy('name')->get()->groupBy(fn (stdClass $o): string => (string) ($o->pop_id ?? ''));
        $customers = $db->table('customers')->whereNotNull('pop_id')->selectRaw('pop_id, COUNT(*) as total, SUM(status = \'active\') as active')->groupBy('pop_id')->get()->keyBy('pop_id');

        $onuCounts = $db->table('onus')->selectRaw("olt_id, COUNT(*) as total, SUM(status = 'online') as online, SUM(status = 'offline') as offline, SUM(`signal` = 'weak') as weak")
            ->groupBy('olt_id')->get()->keyBy('olt_id');
        // Customers cut off by an offline ONU: only a unit installed at a customer (inventory) can be named.
        $affected = $db->table('onus')->join('inventory_serials', 'inventory_serials.serial', '=', 'onus.serial')->whereNotNull('inventory_serials.customer_id')
            ->where('onus.status', 'offline')->selectRaw('onus.olt_id, COUNT(DISTINCT inventory_serials.customer_id) as n')->groupBy('onus.olt_id')->pluck('n', 'olt_id');

        $pops = [];
        $popRows = $db->table('pops')->where('is_active', true)->orderBy('name')->get(['id', 'name']);
        $keys = $popRows->map(fn (stdClass $p): array => ['id' => (int) $p->id, 'name' => (string) $p->name])->all();
        if ($routers->has('') || $olts->has('')) {
            $keys[] = ['id' => null, 'name' => ''];
        }

        $totals = ['pops' => count($popRows), 'routers' => 0, 'routers_down' => 0, 'olts' => 0, 'olts_down' => 0, 'onus' => 0, 'onus_offline' => 0, 'onus_weak' => 0, 'customers_affected' => 0];
        foreach ($keys as $k) {
            $key = $k['id'] === null ? '' : (string) $k['id'];
            $c = $k['id'] === null ? null : $customers->get($k['id']);
            $rows = [];
            foreach ($routers->get($key, collect()) as $r) {
                $totals['routers']++;
                $totals['routers_down'] += $r->status === 'down' ? 1 : 0;
                $rows[] = ['id' => (int) $r->id, 'name' => (string) $r->name, 'type' => (string) $r->type, 'status' => (string) $r->status];
            }
            $oltRows = [];
            foreach ($olts->get($key, collect()) as $o) {
                $n = $onuCounts->get($o->id);
                $oltRows[] = $this->olt($o, $n, (int) ($affected[$o->id] ?? 0));
                $totals['olts']++;
                $totals['olts_down'] += $o->status === 'down' ? 1 : 0;
                $totals['onus'] += (int) ($n->total ?? 0);
                $totals['onus_offline'] += (int) ($n->offline ?? 0);
                $totals['onus_weak'] += (int) ($n->weak ?? 0);
                $totals['customers_affected'] += (int) ($affected[$o->id] ?? 0);
            }
            $pops[] = ['id' => $k['id'], 'name' => $k['name'], 'customers' => (int) ($c->total ?? 0), 'customers_active' => (int) ($c->active ?? 0), 'routers' => $rows, 'olts' => $oltRows];
        }

        return ['pops' => $pops, 'totals' => $totals];
    }

    /** @return array<string, mixed> */
    private function olt(stdClass $o, ?stdClass $n, int $affected): array
    {
        $problems = DB::connection('tenant')->table('onus')->leftJoin('inventory_serials', 'inventory_serials.serial', '=', 'onus.serial')
            ->leftJoin('customers', 'customers.id', '=', 'inventory_serials.customer_id')
            ->where(fn ($w) => $w->where('onus.status', 'offline')->orWhere('onus.signal', 'weak'))
            ->where('onus.olt_id', $o->id)->orderByRaw("onus.status = 'offline' DESC, onus.rx_centi_dbm ASC")->limit(self::PROBLEMS_SHOWN)
            ->get(['onus.id', 'onus.serial', 'onus.label', 'onus.status', 'onus.signal', 'onus.rx_centi_dbm', 'customers.name as customer'])
            ->map(fn (stdClass $r): array => [
                'id' => (int) $r->id, 'serial' => (string) $r->serial, 'label' => $r->label, 'status' => (string) $r->status, 'signal' => (string) $r->signal,
                'rx_dbm' => $r->rx_centi_dbm === null ? null : round(((int) $r->rx_centi_dbm) / 100, 2), 'customer' => $r->customer,
            ])->all();

        return ['id' => (int) $o->id, 'name' => (string) $o->name, 'status' => (string) $o->status, 'is_active' => (bool) $o->is_active,
            'onus' => (int) ($n->total ?? 0), 'online' => (int) ($n->online ?? 0), 'offline' => (int) ($n->offline ?? 0), 'weak' => (int) ($n->weak ?? 0),
            'customers_affected' => $affected, 'problems' => array_values($problems)];
    }
}
