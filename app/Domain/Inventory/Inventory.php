<?php

declare(strict_types=1);

namespace App\Domain\Inventory;

use App\Domain\Billing\BusinessClock;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use App\Domain\Permissions\PermissionResolver;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Equipment and consumables. Stock in the store is the sum of an append-only move log; what staff carry is a small table kept
 * in step with it. Items with their own serial (ONU, router) are tracked one by one, so "where is this ONU?" always has an answer.
 * A technician can only work with what he carries himself: install, bring back, report damage.
 */
final class Inventory
{
    public const CATEGORIES = ['router', 'onu', 'switch', 'cable', 'fiber', 'connector', 'tool', 'other'];

    public const UNITS = ['pcs', 'm'];

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly PermissionResolver $resolver,
        private readonly AuditLogger $audit,
        private readonly BusinessClock $clock,
    ) {}

    public function createItem(int $actorId, string $sku, string $name, string $category, string $unit, bool $serialTracked, int $reorderLevel): int
    {
        $this->authorizer->ensure($actorId, 'inventory.adjust');
        $sku = strtoupper(trim($sku));
        $name = trim($name);
        if (preg_match('/^[A-Z0-9][A-Z0-9._-]{1,39}$/', $sku) !== 1 || $name === '') {
            throw new PermissionException('Give the item a short code (letters, numbers, dash) and a name.');
        }
        if (! in_array($category, self::CATEGORIES, true) || ! in_array($unit, self::UNITS, true)) {
            throw new PermissionException('Pick a valid category and unit.');
        }
        if ($serialTracked && $unit !== 'pcs') {
            throw new PermissionException('Only items counted in pieces can be tracked by serial number.');
        }
        $db = DB::connection('tenant');
        if ($db->table('inventory_items')->where('sku', $sku)->exists()) {
            throw new PermissionException('That item code is already used.');
        }
        $id = (int) $db->table('inventory_items')->insertGetId([
            'sku' => $sku, 'name' => mb_substr($name, 0, 120), 'category' => $category, 'unit' => $unit, 'serial_tracked' => $serialTracked,
            'reorder_level' => max(0, min($reorderLevel, 1_000_000)), 'is_active' => true, 'created_at' => $this->clock->nowUtc(),
        ]);
        $this->audit->record($actorId, 'inventory.item_created', 'allowed', 'inventory_item', $id, meta: ['sku' => $sku]);

        return $id;
    }

    /**
     * Goods arrive in the store. Serial items need exactly one serial number per unit.
     *
     * @param  list<string>  $serials
     */
    public function receive(int $actorId, int $itemId, int $quantity, array $serials, ?int $unitCostMinor, ?string $supplier, ?string $note): void
    {
        $this->authorizer->ensure($actorId, 'inventory.move');
        $this->denyIfTechnician($actorId);
        DB::connection('tenant')->transaction(function () use ($actorId, $itemId, $quantity, $serials, $unitCostMinor, $supplier, $note): void {
            $db = DB::connection('tenant');
            $item = $this->item($itemId);
            $serials = array_values(array_unique(array_filter(array_map(fn (string $s): string => strtoupper(trim($s)), $serials), fn (string $s): bool => $s !== '')));
            if ($item->serial_tracked) {
                $quantity = count($serials);
                if ($quantity < 1) {
                    throw new PermissionException('Enter the serial number of every unit.');
                }
                foreach ($serials as $s) {
                    if (preg_match('/^[A-Z0-9:._-]{3,64}$/', $s) !== 1) {
                        throw new PermissionException("“{$s}” is not a valid serial number.");
                    }
                }
                if ($db->table('inventory_serials')->whereIn('serial', $serials)->exists()) {
                    throw new PermissionException('One of these serial numbers is already in stock.');
                }
            }
            $this->assertQuantity($quantity);
            $now = $this->clock->nowUtc();
            if ($item->serial_tracked) {
                foreach ($serials as $s) {
                    $sid = (int) $db->table('inventory_serials')->insertGetId(['item_id' => $itemId, 'serial' => $s, 'status' => 'in_stock', 'created_at' => $now, 'updated_at' => $now]);
                    $this->move($itemId, 'receive', 1, 1, $actorId, $sid, null, null, $unitCostMinor, $supplier, $note);
                }
            } else {
                $this->move($itemId, 'receive', $quantity, $quantity, $actorId, null, null, null, $unitCostMinor, $supplier, $note);
            }
            $this->audit->record($actorId, 'inventory.received', 'allowed', 'inventory_item', $itemId, meta: ['quantity' => $quantity]);
        });
    }

    /**
     * Store → staff member.
     *
     * @param  list<string>  $serials
     */
    public function issue(int $actorId, int $itemId, int $quantity, array $serials, int $staffId, ?string $note): void
    {
        $this->authorizer->ensure($actorId, 'inventory.move');
        $this->denyIfTechnician($actorId);
        DB::connection('tenant')->transaction(function () use ($actorId, $itemId, $quantity, $serials, $staffId, $note): void {
            $db = DB::connection('tenant');
            $item = $this->item($itemId);
            $this->assertStaff($staffId);
            $ids = $item->serial_tracked ? $this->serialIds($itemId, $serials, 'in_stock', null) : [];
            $quantity = $item->serial_tracked ? count($ids) : $quantity;
            $this->assertQuantity($quantity);
            if ($this->storeQuantity($itemId, true) < $quantity) {
                throw new PermissionException('There is not enough in the store.');
            }
            foreach ($ids as $sid) {
                $db->table('inventory_serials')->where('id', $sid)->update(['status' => 'with_staff', 'holder_user_id' => $staffId, 'customer_id' => null, 'updated_at' => $this->clock->nowUtc()]);
                $this->move($itemId, 'issue', 1, -1, $actorId, $sid, $staffId, null, null, null, $note);
            }
            if ($ids === []) {
                $this->move($itemId, 'issue', $quantity, -$quantity, $actorId, null, $staffId, null, null, null, $note);
            }
            $this->holding($staffId, $itemId, $quantity);
            $this->audit->record($actorId, 'inventory.issued', 'allowed', 'inventory_item', $itemId, meta: ['quantity' => $quantity, 'to' => $staffId]);
        });
    }

    /**
     * Staff member → store. A technician can only return what he carries.
     *
     * @param  list<string>  $serials
     */
    public function giveBack(int $actorId, int $itemId, int $quantity, array $serials, ?int $staffId, ?string $note): void
    {
        $this->authorizer->ensure($actorId, 'inventory.move');
        $staffId = $this->holderFor($actorId, $staffId);
        DB::connection('tenant')->transaction(function () use ($actorId, $itemId, $quantity, $serials, $staffId, $note): void {
            $db = DB::connection('tenant');
            $item = $this->item($itemId);
            $ids = $item->serial_tracked ? $this->serialIds($itemId, $serials, 'with_staff', $staffId) : [];
            $quantity = $item->serial_tracked ? count($ids) : $quantity;
            $this->assertQuantity($quantity);
            $this->holding($staffId, $itemId, -$quantity);
            foreach ($ids as $sid) {
                $db->table('inventory_serials')->where('id', $sid)->update(['status' => 'in_stock', 'holder_user_id' => null, 'updated_at' => $this->clock->nowUtc()]);
                $this->move($itemId, 'return', 1, 1, $actorId, $sid, $staffId, null, null, null, $note);
            }
            if ($ids === []) {
                $this->move($itemId, 'return', $quantity, $quantity, $actorId, null, $staffId, null, null, null, $note);
            }
            $this->audit->record($actorId, 'inventory.returned', 'allowed', 'inventory_item', $itemId, meta: ['quantity' => $quantity, 'from' => $staffId]);
        });
    }

    /**
     * Fitted at a customer's place, from the staff member's own stock (a manager may also fit straight from the store).
     *
     * @param  list<string>  $serials
     */
    public function install(int $actorId, int $itemId, int $quantity, array $serials, int $customerId, ?int $staffId, ?string $note): void
    {
        $this->authorizer->ensure($actorId, 'inventory.move');
        $fromStore = $staffId === null && ! $this->isTechnicianOnly($actorId);
        $staffId = $fromStore ? null : $this->holderFor($actorId, $staffId);
        DB::connection('tenant')->transaction(function () use ($actorId, $itemId, $quantity, $serials, $customerId, $staffId, $fromStore, $note): void {
            $db = DB::connection('tenant');
            $item = $this->item($itemId);
            if (! $db->table('customers')->where('id', $customerId)->exists()) {
                throw new PermissionException('Pick the customer.');
            }
            $ids = $item->serial_tracked ? $this->serialIds($itemId, $serials, $fromStore ? 'in_stock' : 'with_staff', $staffId) : [];
            $quantity = $item->serial_tracked ? count($ids) : $quantity;
            $this->assertQuantity($quantity);
            if ($fromStore) {
                if ($this->storeQuantity($itemId, true) < $quantity) {
                    throw new PermissionException('There is not enough in the store.');
                }
            } else {
                $this->holding((int) $staffId, $itemId, -$quantity);
            }
            $storeDelta = $fromStore ? -1 : 0;
            foreach ($ids as $sid) {
                $db->table('inventory_serials')->where('id', $sid)->update(['status' => 'installed', 'holder_user_id' => null, 'customer_id' => $customerId, 'updated_at' => $this->clock->nowUtc()]);
                $this->move($itemId, 'install', 1, $storeDelta, $actorId, $sid, $staffId, $customerId, null, null, $note);
            }
            if ($ids === []) {
                $this->move($itemId, 'install', $quantity, $fromStore ? -$quantity : 0, $actorId, null, $staffId, $customerId, null, null, $note);
            }
            $this->audit->record($actorId, 'inventory.installed', 'allowed', 'inventory_item', $itemId, meta: ['quantity' => $quantity, 'customer_id' => $customerId]);
        });
    }

    /** A serial unit taken back from a customer (upgrade, termination). It goes to the staff member's hands, then back to the store. */
    public function recover(int $actorId, int $itemId, string $serial, ?int $staffId, ?string $note): void
    {
        $this->authorizer->ensure($actorId, 'inventory.move');
        $staffId = $this->holderFor($actorId, $staffId);
        DB::connection('tenant')->transaction(function () use ($actorId, $itemId, $serial, $staffId, $note): void {
            $db = DB::connection('tenant');
            $this->item($itemId);
            $row = $db->table('inventory_serials')->where('item_id', $itemId)->where('serial', strtoupper(trim($serial)))->lockForUpdate()->first();
            if ($row === null || $row->status !== 'installed') {
                throw new PermissionException('That unit is not installed at a customer.');
            }
            $db->table('inventory_serials')->where('id', $row->id)->update(['status' => 'with_staff', 'holder_user_id' => $staffId, 'updated_at' => $this->clock->nowUtc()]);
            $this->holding($staffId, $itemId, 1);
            $this->move($itemId, 'recover', 1, 0, $actorId, (int) $row->id, $staffId, $row->customer_id === null ? null : (int) $row->customer_id, null, null, $note);
            $this->audit->record($actorId, 'inventory.recovered', 'allowed', 'inventory_item', $itemId, meta: ['serial' => $row->serial]);
        });
    }

    /**
     * Broken or lost units, from the store or from a staff member's stock. The reason is mandatory.
     *
     * @param  list<string>  $serials
     */
    public function damage(int $actorId, int $itemId, int $quantity, array $serials, ?int $staffId, bool $lost, string $reason): void
    {
        $this->authorizer->ensure($actorId, 'inventory.move');
        $reason = trim($reason);
        if ($reason === '') {
            throw new PermissionException('Say what happened.');
        }
        $fromStore = $staffId === null && ! $this->isTechnicianOnly($actorId);
        $staffId = $fromStore ? null : $this->holderFor($actorId, $staffId);
        DB::connection('tenant')->transaction(function () use ($actorId, $itemId, $quantity, $serials, $staffId, $fromStore, $lost, $reason): void {
            $db = DB::connection('tenant');
            $item = $this->item($itemId);
            $ids = $item->serial_tracked ? $this->serialIds($itemId, $serials, $fromStore ? 'in_stock' : 'with_staff', $staffId) : [];
            $quantity = $item->serial_tracked ? count($ids) : $quantity;
            $this->assertQuantity($quantity);
            if ($fromStore) {
                if ($this->storeQuantity($itemId, true) < $quantity) {
                    throw new PermissionException('There is not enough in the store.');
                }
            } else {
                $this->holding((int) $staffId, $itemId, -$quantity);
            }
            foreach ($ids as $sid) {
                $db->table('inventory_serials')->where('id', $sid)->update(['status' => $lost ? 'lost' : 'damaged', 'holder_user_id' => null, 'updated_at' => $this->clock->nowUtc()]);
                $this->move($itemId, 'damage', 1, $fromStore ? -1 : 0, $actorId, $sid, $staffId, null, null, null, ($lost ? 'LOST: ' : '').$reason);
            }
            if ($ids === []) {
                $this->move($itemId, 'damage', $quantity, $fromStore ? -$quantity : 0, $actorId, null, $staffId, null, null, null, ($lost ? 'LOST: ' : '').$reason);
            }
            $this->audit->record($actorId, 'inventory.damaged', 'allowed', 'inventory_item', $itemId, meta: ['quantity' => $quantity, 'lost' => $lost, 'reason' => $reason]);
        });
    }

    /** Stock-take correction for items without serials: set what is really on the shelf. Needs a reason. */
    public function adjustTo(int $actorId, int $itemId, int $counted, string $reason): void
    {
        $this->authorizer->ensure($actorId, 'inventory.adjust');
        $reason = trim($reason);
        if ($reason === '' || $counted < 0 || $counted > 10_000_000) {
            throw new PermissionException('Enter the counted quantity and the reason.');
        }
        DB::connection('tenant')->transaction(function () use ($actorId, $itemId, $counted, $reason): void {
            $item = $this->item($itemId);
            if ($item->serial_tracked) {
                throw new PermissionException('Serial items are corrected one unit at a time (damage or lost).');
            }
            $delta = $counted - $this->storeQuantity($itemId, true);
            if ($delta === 0) {
                return;
            }
            $this->move($itemId, 'adjust', abs($delta), $delta, $actorId, null, null, null, null, null, $reason);
            $this->audit->record($actorId, 'inventory.adjusted', 'allowed', 'inventory_item', $itemId, meta: ['delta' => $delta, 'reason' => $reason]);
        });
    }

    /**
     * Items with store quantity, what staff carry, and low-stock flags. A technician sees only his own stock.
     *
     * @return array{items: list<array<string, mixed>>, low: int, mine_only: bool}
     */
    public function stock(int $actorId, ?string $category = null): array
    {
        $this->authorizer->ensure($actorId, 'inventory.view', readOnly: true);
        $mineOnly = $this->isTechnicianOnly($actorId);
        $db = DB::connection('tenant');
        $q = $db->table('inventory_items')->where('is_active', true)->orderBy('category')->orderBy('name');
        if ($category !== null && in_array($category, self::CATEGORIES, true)) {
            $q->where('category', $category);
        }
        $items = [];
        $low = 0;
        foreach ($q->get() as $i) {
            $store = $this->storeQuantity((int) $i->id);
            $carried = (int) $db->table('inventory_holdings')->where('item_id', $i->id)->sum('quantity');
            $mine = (int) $db->table('inventory_holdings')->where('item_id', $i->id)->where('user_id', $actorId)->sum('quantity');
            if ($mineOnly && $mine === 0) {
                continue;
            }
            $isLow = (int) $i->reorder_level > 0 && $store <= (int) $i->reorder_level;
            $low += $isLow && ! $mineOnly ? 1 : 0;
            $items[] = ['id' => (int) $i->id, 'sku' => (string) $i->sku, 'name' => (string) $i->name, 'category' => (string) $i->category, 'unit' => (string) $i->unit,
                'serial_tracked' => (bool) $i->serial_tracked, 'reorder_level' => (int) $i->reorder_level,
                'store' => $mineOnly ? null : $store, 'carried' => $mineOnly ? null : $carried, 'mine' => $mine, 'low' => $mineOnly ? false : $isLow];
        }

        return ['items' => $items, 'low' => $low, 'mine_only' => $mineOnly];
    }

    /**
     * Who carries what, and every serial that is not in the store.
     *
     * @return array{holdings: list<array<string, mixed>>, units: list<array<string, mixed>>}
     */
    public function whereIsIt(int $actorId, ?int $itemId = null): array
    {
        $this->authorizer->ensure($actorId, 'inventory.view', readOnly: true);
        $mineOnly = $this->isTechnicianOnly($actorId);
        $db = DB::connection('tenant');
        $h = $db->table('inventory_holdings')->join('inventory_items', 'inventory_items.id', '=', 'inventory_holdings.item_id')->join('users', 'users.id', '=', 'inventory_holdings.user_id')
            ->where('inventory_holdings.quantity', '>', 0);
        $u = $db->table('inventory_serials')->join('inventory_items', 'inventory_items.id', '=', 'inventory_serials.item_id')->leftJoin('users', 'users.id', '=', 'inventory_serials.holder_user_id')
            ->leftJoin('customers', 'customers.id', '=', 'inventory_serials.customer_id')->where('inventory_serials.status', '!=', 'in_stock');
        if ($mineOnly) {
            $h->where('inventory_holdings.user_id', $actorId);
            $u->where('inventory_serials.holder_user_id', $actorId);
        }
        if ($itemId !== null) {
            $h->where('inventory_holdings.item_id', $itemId);
            $u->where('inventory_serials.item_id', $itemId);
        }

        return [
            'holdings' => array_values($h->orderBy('users.name')->get(['users.name as staff', 'inventory_items.name as item', 'inventory_items.unit', 'inventory_holdings.quantity'])
                ->map(fn (stdClass $r): array => ['staff' => (string) $r->staff, 'item' => (string) $r->item, 'unit' => (string) $r->unit, 'quantity' => (int) $r->quantity])->all()),
            'units' => array_values($u->orderByDesc('inventory_serials.updated_at')->limit(300)
                ->get(['inventory_serials.serial', 'inventory_serials.status', 'inventory_items.name as item', 'users.name as holder', 'customers.name as customer', 'inventory_serials.updated_at'])
                ->map(fn (stdClass $r): array => ['serial' => (string) $r->serial, 'status' => (string) $r->status, 'item' => (string) $r->item, 'holder' => $r->holder, 'customer' => $r->customer, 'at' => (string) $r->updated_at])->all()),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function history(int $actorId, ?int $itemId = null, int $limit = 100): array
    {
        $this->authorizer->ensure($actorId, 'inventory.view', readOnly: true);
        $db = DB::connection('tenant');
        $q = $db->table('inventory_moves')->join('inventory_items', 'inventory_items.id', '=', 'inventory_moves.item_id')->leftJoin('inventory_serials', 'inventory_serials.id', '=', 'inventory_moves.serial_id')
            ->leftJoin('users as staff', 'staff.id', '=', 'inventory_moves.holder_user_id')->leftJoin('customers', 'customers.id', '=', 'inventory_moves.customer_id');
        if ($this->isTechnicianOnly($actorId)) {
            $q->where('inventory_moves.holder_user_id', $actorId);
        }
        if ($itemId !== null) {
            $q->where('inventory_moves.item_id', $itemId);
        }

        return array_values($q->orderByDesc('inventory_moves.id')->limit(max(1, min($limit, 300)))
            ->get(['inventory_moves.*', 'inventory_items.name as item', 'inventory_serials.serial', 'staff.name as staff', 'customers.name as customer'])
            ->map(fn (stdClass $r): array => ['id' => (int) $r->id, 'at' => (string) $r->created_at, 'kind' => (string) $r->kind, 'item' => (string) $r->item, 'units' => (int) $r->units, 'serial' => $r->serial,
                'staff' => $r->staff, 'customer' => $r->customer, 'supplier' => $r->supplier, 'note' => $r->note])->all());
    }

    private function storeQuantity(int $itemId, bool $lock = false): int
    {
        $q = DB::connection('tenant')->table('inventory_moves')->where('item_id', $itemId);
        if ($lock) {
            // serialise stock changes of one item: the item row is the lock
            DB::connection('tenant')->table('inventory_items')->where('id', $itemId)->lockForUpdate()->first();
        }

        return (int) $q->sum('quantity');
    }

    /** Adds to or takes from a staff member's carried stock; never lets it go below zero. */
    private function holding(int $userId, int $itemId, int $delta): void
    {
        $db = DB::connection('tenant');
        $row = $db->table('inventory_holdings')->where('user_id', $userId)->where('item_id', $itemId)->lockForUpdate()->first();
        $new = ($row === null ? 0 : (int) $row->quantity) + $delta;
        if ($new < 0) {
            throw new PermissionException('That staff member does not carry that many.');
        }
        if ($row === null) {
            $db->table('inventory_holdings')->insert(['user_id' => $userId, 'item_id' => $itemId, 'quantity' => $new]);
        } else {
            $db->table('inventory_holdings')->where('user_id', $userId)->where('item_id', $itemId)->update(['quantity' => $new]);
        }
    }

    private function move(int $itemId, string $kind, int $units, int $storeDelta, int $actorId, ?int $serialId, ?int $holder, ?int $customerId, ?int $unitCost, ?string $supplier, ?string $note): int
    {
        return (int) DB::connection('tenant')->table('inventory_moves')->insertGetId([
            'item_id' => $itemId, 'kind' => $kind, 'units' => $units, 'quantity' => $storeDelta, 'serial_id' => $serialId, 'holder_user_id' => $holder, 'customer_id' => $customerId,
            'unit_cost_minor' => $unitCost, 'supplier' => $supplier === null || trim($supplier) === '' ? null : mb_substr(trim($supplier), 0, 120),
            'note' => $note === null || trim($note) === '' ? null : mb_substr(trim($note), 0, 255), 'created_by' => $actorId, 'created_at' => $this->clock->nowUtc(),
        ]);
    }

    private function item(int $id): stdClass
    {
        $item = DB::connection('tenant')->table('inventory_items')->where('id', $id)->where('is_active', true)->first();

        return $item ?? throw new PermissionException('Unknown item.');
    }

    private function assertQuantity(int $q): void
    {
        if ($q < 1 || $q > 1_000_000) {
            throw new PermissionException('Enter a quantity above zero.');
        }
    }

    private function assertStaff(int $userId): void
    {
        if (! DB::connection('tenant')->table('users')->where('id', $userId)->exists()) {
            throw new PermissionException('Pick the staff member.');
        }
    }

    /**
     * Resolve the serials by number; every one must exist, belong to the item and be in the expected state (and with the expected holder).
     *
     * @param  list<string>  $serials
     * @return list<int>
     */
    private function serialIds(int $itemId, array $serials, string $status, ?int $holder): array
    {
        $serials = array_values(array_unique(array_filter(array_map(fn (string $s): string => strtoupper(trim($s)), $serials), fn (string $s): bool => $s !== '')));
        if ($serials === []) {
            throw new PermissionException('Enter the serial number of every unit.');
        }
        $rows = DB::connection('tenant')->table('inventory_serials')->where('item_id', $itemId)->whereIn('serial', $serials)->lockForUpdate()->get();
        if ($rows->count() !== count($serials)) {
            throw new PermissionException('One of those serial numbers is not known for this item.');
        }
        foreach ($rows as $r) {
            if ($r->status !== $status || ($holder !== null && (int) $r->holder_user_id !== $holder)) {
                throw new PermissionException("{$r->serial} is not available for this.");
            }
        }

        return array_values($rows->pluck('id')->map(fn (mixed $v): int => (int) $v)->all());
    }

    /** A technician can only act for himself; a manager may name the staff member. */
    private function holderFor(int $actorId, ?int $staffId): int
    {
        if ($this->isTechnicianOnly($actorId)) {
            if ($staffId !== null && $staffId !== $actorId) {
                throw new PermissionException('You can only use the stock you carry yourself.');
            }

            return $actorId;
        }
        if ($staffId === null) {
            throw new PermissionException('Pick the staff member.');
        }
        $this->assertStaff($staffId);

        return $staffId;
    }

    private function denyIfTechnician(int $actorId): void
    {
        if ($this->isTechnicianOnly($actorId)) {
            throw new PermissionException('Only the store keeper can do that.');
        }
    }

    private function isTechnicianOnly(int $actorId): bool
    {
        $codes = $this->resolver->roleCodes($actorId);

        return in_array('technician', $codes, true) && array_intersect($codes, ['owner', 'manager', 'accountant']) === [];
    }
}
