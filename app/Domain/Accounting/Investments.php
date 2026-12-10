<?php

declare(strict_types=1);

namespace App\Domain\Accounting;

use App\Domain\Billing\BusinessClock;
use App\Domain\Ledger\Dto\JournalData;
use App\Domain\Ledger\Dto\JournalLineData as L;
use App\Domain\Ledger\LedgerService;
use App\Domain\Ledger\Models\Journal;
use App\Domain\Ledger\Money;
use App\Domain\Payments\PaymentService;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use App\Domain\Permissions\PermissionResolver;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Money spent on things that last (routers, OLTs, fibre, ONUs…). It is an asset, not a running cost, so it never touches
 * the profit and loss; the ledger moves it from the paying account into FIXED_ASSETS. Who may enter and approve follows the
 * same limits as expenses.
 */
final class Investments
{
    public const TYPES = ['router', 'olt', 'switch', 'fiber', 'onu', 'power', 'tools', 'vehicle', 'other'];

    public const STATUSES = ['pending', 'approved', 'rejected', 'void'];

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly PermissionResolver $resolver,
        private readonly AuditLogger $audit,
        private readonly LedgerService $ledger,
        private readonly BusinessClock $clock,
    ) {}

    /** @return array{id: int, status: string} */
    public function create(int $actorId, string $type, string $name, int $quantity, int $amountMinor, int $moneyAccountId, string $date, ?string $supplier, ?int $zoneId, ?int $popId, ?int $routerId, ?string $note): array
    {
        $this->authorizer->ensure($actorId, 'expenses.create');
        $name = trim($name);
        if (! in_array($type, self::TYPES, true) || $name === '') {
            throw new PermissionException('Pick what was bought and give it a name.');
        }
        if ($amountMinor < 1 || $amountMinor > 100_000_000_00 || $quantity < 1 || $quantity > 100_000) {
            throw new PermissionException('Enter an amount and a quantity above zero.');
        }
        $day = $this->date($date);
        if ($day->greaterThan($this->clock->today())) {
            throw new PermissionException('A purchase cannot be dated in the future.');
        }
        $db = DB::connection('tenant');
        if (! $db->table('money_accounts')->where('id', $moneyAccountId)->where('is_active', true)->exists()) {
            throw new PermissionException('Pick the account the money was paid from.');
        }
        if ($popId !== null) {
            $pop = $db->table('pops')->where('id', $popId)->first() ?? throw new PermissionException('Unknown POP.');
            $zoneId ??= (int) $pop->zone_id; // a POP always sits in one zone
            if ($zoneId !== (int) $pop->zone_id) {
                throw new PermissionException('That POP is in a different zone.');
            }
        }
        if ($zoneId !== null && ! $db->table('zones')->where('id', $zoneId)->exists()) {
            throw new PermissionException('Unknown zone.');
        }
        if ($routerId !== null) {
            $router = $db->table('routers')->where('id', $routerId)->first() ?? throw new PermissionException('Unknown router.');
            if ($popId === null && $router->pop_id !== null) {
                $popId = (int) $router->pop_id;
                $zoneId ??= (int) $db->table('pops')->where('id', $popId)->value('zone_id');
            }
        }
        $auto = $this->resolver->check($actorId, 'expenses.approve', null, $amountMinor)->allowed();

        return $db->transaction(function () use ($db, $actorId, $type, $name, $quantity, $amountMinor, $moneyAccountId, $day, $supplier, $zoneId, $popId, $routerId, $note, $auto): array {
            $id = (int) $db->table('investments')->insertGetId([
                'asset_type' => $type, 'name' => mb_substr($name, 0, 120), 'quantity' => $quantity, 'amount_minor' => $amountMinor, 'money_account_id' => $moneyAccountId,
                'purchase_date' => $day->toDateString(), 'supplier' => $supplier === null || trim($supplier) === '' ? null : mb_substr(trim($supplier), 0, 120),
                'zone_id' => $zoneId, 'pop_id' => $popId, 'router_id' => $routerId, 'note' => $note === null || trim($note) === '' ? null : mb_substr(trim($note), 0, 255),
                'status' => 'pending', 'created_by' => $actorId, 'created_at' => $this->clock->nowUtc(),
            ]);
            $this->audit->record($actorId, 'investment.created', 'allowed', 'investment', $id, meta: ['amount_minor' => $amountMinor, 'auto' => $auto]);
            if ($auto) {
                $this->approveRow($id, $actorId, null);
            }

            return ['id' => $id, 'status' => $auto ? 'approved' : 'pending'];
        });
    }

    public function approve(int $actorId, int $id, ?string $note = null): void
    {
        DB::connection('tenant')->transaction(function () use ($actorId, $id, $note): void {
            $r = $this->lock($id);
            $this->authorizer->ensure($actorId, 'expenses.approve', amount: (int) $r->amount_minor);
            if ($r->status !== 'pending') {
                throw new PermissionException('This purchase is no longer waiting for approval.');
            }
            $this->approveRow($id, $actorId, $note);
        });
    }

    public function reject(int $actorId, int $id, string $reason): void
    {
        DB::connection('tenant')->transaction(function () use ($actorId, $id, $reason): void {
            $r = $this->lock($id);
            $this->authorizer->ensure($actorId, 'expenses.approve', amount: (int) $r->amount_minor);
            if ($r->status !== 'pending') {
                throw new PermissionException('This purchase is no longer waiting for approval.');
            }
            DB::connection('tenant')->table('investments')->where('id', $id)->update(['status' => 'rejected', 'approved_by' => $actorId, 'approved_at' => $this->clock->nowUtc(), 'decision_note' => mb_substr($reason, 0, 255)]);
            $this->audit->record($actorId, 'investment.rejected', 'allowed', 'investment', $id, meta: ['reason' => $reason]);
        });
    }

    /** Entered by mistake: the ledger gets the mirror image, nothing is deleted. */
    public function void(int $actorId, int $id, string $reason): void
    {
        DB::connection('tenant')->transaction(function () use ($actorId, $id, $reason): void {
            $r = $this->lock($id);
            $this->authorizer->ensure($actorId, 'expenses.approve', amount: (int) $r->amount_minor);
            if ($r->status !== 'approved' || $r->journal_id === null) {
                throw new PermissionException('Only an approved purchase can be cancelled.');
            }
            $journal = Journal::query()->whereKey((int) $r->journal_id)->firstOrFail();
            $this->ledger->reverse($journal, "investment-void:{$id}", 'Purchase cancelled: '.$reason, $actorId);
            DB::connection('tenant')->table('investments')->where('id', $id)->update(['status' => 'void', 'decision_note' => mb_substr($reason, 0, 255)]);
            $this->audit->record($actorId, 'investment.voided', 'allowed', 'investment', $id, meta: ['reason' => $reason, 'amount_minor' => (int) $r->amount_minor]);
        });
    }

    /**
     * @return array{rows: list<array<string, mixed>>, pending: int, pending_minor: int, can_approve: bool}
     */
    public function list(int $actorId, ?string $status = null, ?string $type = null, ?int $zoneId = null, int $limit = 200): array
    {
        $this->assertCanView($actorId);
        $db = DB::connection('tenant');
        $q = $db->table('investments')->join('money_accounts', 'money_accounts.id', '=', 'investments.money_account_id')
            ->leftJoin('zones', 'zones.id', '=', 'investments.zone_id')->leftJoin('pops', 'pops.id', '=', 'investments.pop_id')
            ->leftJoin('routers', 'routers.id', '=', 'investments.router_id')->leftJoin('users', 'users.id', '=', 'investments.created_by');
        if ($status !== null && in_array($status, self::STATUSES, true)) {
            $q->where('investments.status', $status);
        }
        if ($type !== null && in_array($type, self::TYPES, true)) {
            $q->where('investments.asset_type', $type);
        }
        if ($zoneId !== null) {
            $q->where('investments.zone_id', $zoneId);
        }
        $rows = $q->orderByDesc('investments.purchase_date')->orderByDesc('investments.id')->limit(max(1, min($limit, 500)))
            ->get(['investments.*', 'money_accounts.name as account', 'zones.name as zone', 'pops.name as pop', 'routers.name as router', 'users.name as entered_by'])
            ->map(fn (stdClass $r): array => [
                'id' => (int) $r->id, 'date' => (string) $r->purchase_date, 'type' => (string) $r->asset_type, 'name' => (string) $r->name, 'quantity' => (int) $r->quantity,
                'amount_minor' => (int) $r->amount_minor, 'account' => (string) $r->account, 'supplier' => $r->supplier, 'zone' => $r->zone, 'pop' => $r->pop, 'router' => $r->router,
                'note' => $r->note, 'status' => (string) $r->status, 'entered_by' => $r->entered_by, 'decision_note' => $r->decision_note,
            ])->all();
        $pending = $db->table('investments')->where('status', 'pending');

        return ['rows' => array_values($rows), 'pending' => (clone $pending)->count(), 'pending_minor' => (int) (clone $pending)->sum('amount_minor'),
            'can_approve' => $this->resolver->check($actorId, 'expenses.approve')->allowed()];
    }

    /**
     * Total invested, by kind of asset, and by zone against what customers in that zone have paid since the first purchase there
     * (so the owner can see when a build-out pays for itself).
     *
     * @return array{total_minor: int, by_type: list<array<string, mixed>>, by_zone: list<array<string, mixed>>}
     */
    public function summary(int $actorId): array
    {
        $this->authorizer->ensure($actorId, 'reports.financial', readOnly: true);
        $db = DB::connection('tenant');
        $approved = fn () => $db->table('investments')->where('status', 'approved');
        $byType = $approved()->groupBy('asset_type')->orderByDesc(DB::raw('SUM(amount_minor)'))->selectRaw('asset_type, COUNT(*) as items, SUM(amount_minor) as amount_minor')->get()
            ->map(fn (stdClass $r): array => ['type' => (string) $r->asset_type, 'items' => (int) $r->items, 'amount_minor' => (int) $r->amount_minor])->all();

        $zones = $approved()->leftJoin('zones', 'zones.id', '=', 'investments.zone_id')->groupBy('investments.zone_id', 'zones.name')
            ->selectRaw('investments.zone_id as zone_id, zones.name as zone, MIN(investments.purchase_date) as since, SUM(investments.amount_minor) as invested')->get();
        $byZone = [];
        foreach ($zones as $z) {
            $collected = $z->zone_id === null ? null : (int) $db->table('payments')->join('customers', 'customers.id', '=', 'payments.customer_id')
                ->where('customers.zone_id', (int) $z->zone_id)->where('payments.status', 'completed')->where('payments.received_at', '>=', $z->since.' 00:00:00')->sum('payments.amount_minor');
            $invested = (int) $z->invested;
            $byZone[] = ['zone' => $z->zone === null ? null : (string) $z->zone, 'since' => (string) $z->since, 'invested_minor' => $invested, 'collected_minor' => $collected,
                'recovered_pct' => $collected === null ? null : (int) min(999, intdiv($collected * 100, max(1, $invested)))];
        }
        usort($byZone, fn (array $a, array $b): int => $b['invested_minor'] <=> $a['invested_minor']);

        return ['total_minor' => (int) $approved()->sum('amount_minor'), 'by_type' => array_values($byType), 'by_zone' => $byZone];
    }

    private function approveRow(int $id, int $actorId, ?string $note): void
    {
        $db = DB::connection('tenant');
        $r = $db->table('investments')->where('id', $id)->first() ?? throw new PermissionException('Unknown purchase.');
        $account = $db->table('money_accounts')->where('id', $r->money_account_id)->first() ?? throw new PermissionException('Unknown money account.');
        $amount = Money::ofMinor((int) $r->amount_minor);
        $journalId = $this->ledger->post(new JournalData('investment', $this->date((string) $r->purchase_date), "investment:{$id}", [
            L::debit('FIXED_ASSETS', $amount),
            L::credit(PaymentService::LEDGER[$account->kind] ?? 'CASH_ON_HAND', $amount, 'money_account', (int) $r->money_account_id),
        ], 'investment', $id, 'Purchase: '.$r->name, $actorId))->id;
        $db->table('investments')->where('id', $id)->update([
            'status' => 'approved', 'journal_id' => $journalId, 'approved_by' => $actorId, 'approved_at' => $this->clock->nowUtc(),
            'decision_note' => $note === null ? null : mb_substr($note, 0, 255),
        ]);
        $this->audit->record($actorId, 'investment.approved', 'allowed', 'investment', $id, meta: ['amount_minor' => (int) $r->amount_minor]);
    }

    private function lock(int $id): stdClass
    {
        return DB::connection('tenant')->table('investments')->where('id', $id)->lockForUpdate()->first() ?? throw new PermissionException('Unknown purchase.');
    }

    private function assertCanView(int $actorId): void
    {
        if (! $this->resolver->check($actorId, 'expenses.create', readOnly: true)->allowed()) {
            $this->authorizer->ensure($actorId, 'reports.financial', readOnly: true);
        }
    }

    private function date(string $value): CarbonImmutable
    {
        try {
            $d = CarbonImmutable::createFromFormat('!Y-m-d', $value, 'Asia/Dhaka');
        } catch (InvalidFormatException) {
            $d = null;
        }
        if ($d === null || $d->format('Y-m-d') !== $value) {
            throw new PermissionException('Pick a valid date.');
        }

        return $d;
    }
}
