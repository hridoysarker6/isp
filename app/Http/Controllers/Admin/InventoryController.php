<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Inventory\Inventory;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class InventoryController extends Controller
{
    use ResolvesActor;

    public function __construct(private readonly Inventory $inventory) {}

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);
        $category = (string) $request->query('category', '');
        $item = (int) $request->query('item', 0);
        $db = DB::connection('tenant');

        return Inertia::render('admin/Inventory', [
            'stock' => $this->inventory->stock($actor, $category === '' ? null : $category),
            'where' => $this->inventory->whereIsIt($actor, $item > 0 ? $item : null),
            'history' => $this->inventory->history($actor, $item > 0 ? $item : null),
            'categories' => Inventory::CATEGORIES,
            'units' => Inventory::UNITS,
            'staff' => $db->table('users')->where('status', 'active')->orderBy('name')->get(['id', 'name'])->map(fn ($r): array => (array) $r)->all(),
            'filters' => ['category' => $category, 'item' => $item],
            'me' => $actor,
        ]);
    }

    public function storeItem(Request $request): RedirectResponse
    {
        $d = $request->validate(['sku' => ['required', 'string', 'max:40'], 'name' => ['required', 'string', 'max:120'], 'category' => ['required', 'string', 'max:16'],
            'unit' => ['required', 'string', 'max:8'], 'serial_tracked' => ['boolean'], 'reorder_level' => ['nullable', 'integer', 'min:0', 'max:1000000']]);
        $this->inventory->createItem($this->actor($request), $d['sku'], $d['name'], $d['category'], $d['unit'], (bool) ($d['serial_tracked'] ?? false), (int) ($d['reorder_level'] ?? 0));

        return back()->with('status', 'The item is added.');
    }

    public function receive(Request $request): RedirectResponse
    {
        $d = $request->validate(['item_id' => ['required', 'integer'], 'quantity' => ['nullable', 'integer', 'min:1', 'max:1000000'], 'serials' => ['nullable', 'string', 'max:20000'],
            'unit_cost' => ['nullable', 'numeric', 'min:0', 'max:99999999'], 'supplier' => ['nullable', 'string', 'max:120'], 'note' => ['nullable', 'string', 'max:255']]);
        $this->inventory->receive($this->actor($request), (int) $d['item_id'], (int) ($d['quantity'] ?? 0), $this->serials($d['serials'] ?? null),
            isset($d['unit_cost']) ? (int) round(((float) $d['unit_cost']) * 100) : null, $d['supplier'] ?? null, $d['note'] ?? null);

        return back()->with('status', 'The stock is added.');
    }

    public function issue(Request $request): RedirectResponse
    {
        $d = $request->validate(['item_id' => ['required', 'integer'], 'quantity' => ['nullable', 'integer', 'min:1', 'max:1000000'], 'serials' => ['nullable', 'string', 'max:20000'],
            'staff_id' => ['required', 'integer'], 'note' => ['nullable', 'string', 'max:255']]);
        $this->inventory->issue($this->actor($request), (int) $d['item_id'], (int) ($d['quantity'] ?? 0), $this->serials($d['serials'] ?? null), (int) $d['staff_id'], $d['note'] ?? null);

        return back()->with('status', 'Handed over to the staff member.');
    }

    public function giveBack(Request $request): RedirectResponse
    {
        $d = $request->validate(['item_id' => ['required', 'integer'], 'quantity' => ['nullable', 'integer', 'min:1', 'max:1000000'], 'serials' => ['nullable', 'string', 'max:20000'],
            'staff_id' => ['nullable', 'integer'], 'note' => ['nullable', 'string', 'max:255']]);
        $this->inventory->giveBack($this->actor($request), (int) $d['item_id'], (int) ($d['quantity'] ?? 0), $this->serials($d['serials'] ?? null), isset($d['staff_id']) ? (int) $d['staff_id'] : null, $d['note'] ?? null);

        return back()->with('status', 'Returned to the store.');
    }

    public function install(Request $request): RedirectResponse
    {
        $d = $request->validate(['item_id' => ['required', 'integer'], 'quantity' => ['nullable', 'integer', 'min:1', 'max:1000000'], 'serials' => ['nullable', 'string', 'max:20000'],
            'customer_id' => ['required', 'integer'], 'staff_id' => ['nullable', 'integer'], 'note' => ['nullable', 'string', 'max:255']]);
        $this->inventory->install($this->actor($request), (int) $d['item_id'], (int) ($d['quantity'] ?? 0), $this->serials($d['serials'] ?? null), (int) $d['customer_id'],
            isset($d['staff_id']) ? (int) $d['staff_id'] : null, $d['note'] ?? null);

        return back()->with('status', 'Recorded as installed.');
    }

    public function recover(Request $request): RedirectResponse
    {
        $d = $request->validate(['item_id' => ['required', 'integer'], 'serial' => ['required', 'string', 'max:64'], 'staff_id' => ['nullable', 'integer'], 'note' => ['nullable', 'string', 'max:255']]);
        $this->inventory->recover($this->actor($request), (int) $d['item_id'], $d['serial'], isset($d['staff_id']) ? (int) $d['staff_id'] : null, $d['note'] ?? null);

        return back()->with('status', 'Taken back from the customer.');
    }

    public function damage(Request $request): RedirectResponse
    {
        $d = $request->validate(['item_id' => ['required', 'integer'], 'quantity' => ['nullable', 'integer', 'min:1', 'max:1000000'], 'serials' => ['nullable', 'string', 'max:20000'],
            'staff_id' => ['nullable', 'integer'], 'lost' => ['boolean'], 'reason' => ['required', 'string', 'max:255']]);
        $this->inventory->damage($this->actor($request), (int) $d['item_id'], (int) ($d['quantity'] ?? 0), $this->serials($d['serials'] ?? null),
            isset($d['staff_id']) ? (int) $d['staff_id'] : null, (bool) ($d['lost'] ?? false), $d['reason']);

        return back()->with('status', 'Recorded.');
    }

    public function adjust(Request $request): RedirectResponse
    {
        $d = $request->validate(['item_id' => ['required', 'integer'], 'counted' => ['required', 'integer', 'min:0', 'max:10000000'], 'reason' => ['required', 'string', 'max:255']]);
        $this->inventory->adjustTo($this->actor($request), (int) $d['item_id'], (int) $d['counted'], $d['reason']);

        return back()->with('status', 'The stock count is corrected.');
    }

    /** @return list<string> */
    private function serials(?string $text): array
    {
        return $text === null ? [] : array_values(array_filter(preg_split('/[\s,;]+/', $text) ?: [], fn (string $s): bool => $s !== ''));
    }
}
