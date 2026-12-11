<?php

declare(strict_types=1);

namespace App\Domain\Hotspot;

use App\Domain\Billing\BusinessClock;
use App\Domain\Ledger\Dto\JournalData;
use App\Domain\Ledger\Dto\JournalLineData as L;
use App\Domain\Ledger\LedgerService;
use App\Domain\Ledger\Models\Journal;
use App\Domain\Ledger\Money;
use App\Domain\Network\NetworkCommands;
use App\Domain\Payments\PaymentService;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use App\Domain\Permissions\PermissionResolver;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Prepaid hotspot vouchers. A batch of codes is printed unsold; selling one takes the money (ledger) and only then
 * queues the hotspot user for the router, so an unsold code cannot be used. The router enforces the time and data limits itself.
 * Plans and batches need `vouchers.manage`, selling `vouchers.sell`, looking `vouchers.view`.
 */
final class Vouchers
{
    public const MAX_BATCH = 500;

    /** No 0/O/1/I/L: a code is read off a slip and typed on a phone. */
    private const ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly PermissionResolver $resolver,
        private readonly AuditLogger $audit,
        private readonly LedgerService $ledger,
        private readonly NetworkCommands $commands,
        private readonly BusinessClock $clock,
    ) {}

    public function createPlan(int $actorId, string $name, int $priceMinor, int $uptimeMinutes, ?int $dataMb, string $profile = 'default'): int
    {
        $this->authorizer->ensure($actorId, 'vouchers.manage');
        $name = trim($name);
        $profile = trim($profile) === '' ? 'default' : trim($profile);
        if ($name === '' || mb_strlen($name) > 80) {
            throw new PermissionException('Give the plan a name.');
        }
        if ($priceMinor < 1 || $priceMinor > 100_000_00) {
            throw new PermissionException('Enter a price above zero.');
        }
        if ($uptimeMinutes < 1 || $uptimeMinutes > 525_600) {
            throw new PermissionException('Enter how long the voucher stays valid online, in minutes.');
        }
        if ($dataMb !== null && ($dataMb < 1 || $dataMb > 10_000_000)) {
            throw new PermissionException('Enter a valid data limit, or leave it empty.');
        }
        if (preg_match('/^[A-Za-z0-9_.\- ]{1,60}$/', $profile) !== 1) {
            throw new PermissionException('The hotspot profile name has characters a router does not accept.');
        }
        $db = DB::connection('tenant');
        if ($db->table('voucher_plans')->where('name', $name)->exists()) {
            throw new PermissionException('A plan with this name already exists.');
        }
        $id = (int) $db->table('voucher_plans')->insertGetId(['name' => $name, 'price_minor' => $priceMinor, 'uptime_minutes' => $uptimeMinutes, 'data_mb' => $dataMb, 'profile' => $profile, 'is_active' => true, 'created_at' => $this->clock->nowUtc()]);
        $this->audit->record($actorId, 'voucher.plan_created', 'allowed', 'voucher_plan', $id, meta: ['price_minor' => $priceMinor]);

        return $id;
    }

    public function setPlanActive(int $actorId, int $planId, bool $active): void
    {
        $this->authorizer->ensure($actorId, 'vouchers.manage');
        $n = DB::connection('tenant')->table('voucher_plans')->where('id', $planId)->update(['is_active' => $active]);
        if ($n === 0 && ! DB::connection('tenant')->table('voucher_plans')->where('id', $planId)->exists()) {
            throw new PermissionException('Unknown plan.');
        }
        $this->audit->record($actorId, $active ? 'voucher.plan_enabled' : 'voucher.plan_disabled', 'allowed', 'voucher_plan', $planId);
    }

    /** @return int the batch id; the codes are read with `batchCodes` */
    public function createBatch(int $actorId, int $planId, int $routerId, int $quantity): int
    {
        $this->authorizer->ensure($actorId, 'vouchers.manage');
        if ($quantity < 1 || $quantity > self::MAX_BATCH) {
            throw new PermissionException('A batch holds 1 to '.self::MAX_BATCH.' vouchers.');
        }
        $db = DB::connection('tenant');
        $db->table('voucher_plans')->where('id', $planId)->where('is_active', true)->first() ?? throw new PermissionException('Pick an active plan.');
        $router = $db->table('routers')->where('id', $routerId)->first() ?? throw new PermissionException('Pick the router that serves this hotspot.');
        if ($router->type !== 'mikrotik') {
            throw new PermissionException('Hotspot vouchers work on MikroTik routers only.');
        }

        return $db->transaction(function () use ($db, $actorId, $planId, $routerId, $quantity): int {
            $now = $this->clock->nowUtc();
            $batch = (int) $db->table('voucher_batches')->insertGetId(['plan_id' => $planId, 'router_id' => $routerId, 'quantity' => $quantity, 'created_by' => $actorId, 'created_at' => $now]);
            $made = 0;
            while ($made < $quantity) {
                $code = $this->code();
                if ($db->table('vouchers')->where('code', $code)->exists()) {
                    continue;
                }
                $db->table('vouchers')->insert(['batch_id' => $batch, 'plan_id' => $planId, 'router_id' => $routerId, 'code' => $code, 'status' => 'unused', 'created_at' => $now]);
                $made++;
            }
            $this->audit->record($actorId, 'voucher.batch_created', 'allowed', 'voucher_batch', $batch, meta: ['plan_id' => $planId, 'quantity' => $quantity]);

            return $batch;
        });
    }

    /**
     * The unsold codes of a batch, for printing. An unsold code is cash, so only `vouchers.manage` sees them.
     *
     * @return list<string>
     */
    public function batchCodes(int $actorId, int $batchId): array
    {
        $this->authorizer->ensure($actorId, 'vouchers.manage');

        return array_values(DB::connection('tenant')->table('vouchers')->where('batch_id', $batchId)->where('status', 'unused')->orderBy('id')->pluck('code')->map(fn ($c): string => (string) $c)->all());
    }

    /**
     * Sell the next unsold voucher of a plan for cash (or mobile money) received now. Returns what to hand the customer.
     *
     * @return array{code: string, plan: string, price_minor: int, uptime_minutes: int, data_mb: ?int}
     */
    public function sell(int $actorId, int $planId, int $moneyAccountId, ?string $note = null): array
    {
        $this->authorizer->ensure($actorId, 'vouchers.sell');
        $db = DB::connection('tenant');

        return $db->transaction(function () use ($db, $actorId, $planId, $moneyAccountId, $note): array {
            $plan = $db->table('voucher_plans')->where('id', $planId)->where('is_active', true)->first() ?? throw new PermissionException('Pick an active plan.');
            $account = $db->table('money_accounts')->where('id', $moneyAccountId)->where('is_active', true)->first() ?? throw new PermissionException('Pick the account the money went into.');
            $v = $db->table('vouchers')->where('plan_id', $planId)->where('status', 'unused')->orderBy('id')->lockForUpdate()->first()
                ?? throw new PermissionException('No unsold voucher is left for this plan. Create a new batch.');
            $price = (int) $plan->price_minor;
            $journalId = $this->ledger->post(new JournalData('payment', $this->clock->today(), "voucher:{$v->id}", [
                L::debit(PaymentService::LEDGER[$account->kind] ?? 'CASH_ON_HAND', Money::ofMinor($price), 'money_account', $moneyAccountId),
                L::credit('REVENUE_SUBSCRIPTION', Money::ofMinor($price)),
            ], 'voucher', (int) $v->id, 'Hotspot voucher: '.$plan->name, $actorId))->id;
            $db->table('vouchers')->where('id', $v->id)->update([
                'status' => 'sold', 'price_minor' => $price, 'money_account_id' => $moneyAccountId, 'journal_id' => $journalId, 'sold_by' => $actorId,
                'sold_at' => $this->clock->nowUtc(), 'note' => $note === null || trim($note) === '' ? null : mb_substr(trim($note), 0, 255),
            ]);
            // Queued inside the transaction: a sale that did not commit leaves no hotspot user behind.
            $this->commands->enqueue((int) $v->router_id, 'create_hotspot_user', [
                'username' => (string) $v->code, 'password' => (string) $v->code, 'profile' => (string) $plan->profile,
                'uptime_minutes' => (int) $plan->uptime_minutes, 'data_mb' => $plan->data_mb === null ? null : (int) $plan->data_mb,
            ], "voucher:{$v->id}:create", null, 'user', $actorId);
            $this->audit->record($actorId, 'voucher.sold', 'allowed', 'voucher', (int) $v->id, meta: ['price_minor' => $price, 'plan_id' => $planId]);

            return ['code' => (string) $v->code, 'plan' => (string) $plan->name, 'price_minor' => $price, 'uptime_minutes' => (int) $plan->uptime_minutes, 'data_mb' => $plan->data_mb === null ? null : (int) $plan->data_mb];
        });
    }

    /** An unsold voucher is simply cancelled. A sold one is taken back: the money is reversed and the hotspot user removed. */
    public function void(int $actorId, int $voucherId, string $reason): void
    {
        $this->authorizer->ensure($actorId, 'vouchers.manage');
        $reason = trim($reason);
        if ($reason === '') {
            throw new PermissionException('Say why the voucher is cancelled.');
        }
        $db = DB::connection('tenant');
        $db->transaction(function () use ($db, $actorId, $voucherId, $reason): void {
            $v = $db->table('vouchers')->where('id', $voucherId)->lockForUpdate()->first() ?? throw new PermissionException('Unknown voucher.');
            if ($v->status === 'void') {
                throw new PermissionException('This voucher is already cancelled.');
            }
            if ($v->status === 'sold') {
                $journal = Journal::query()->whereKey((int) $v->journal_id)->firstOrFail();
                $this->ledger->reverse($journal, "voucher-void:{$voucherId}", 'Voucher cancelled: '.$reason, $actorId);
                $this->commands->enqueue((int) $v->router_id, 'remove_hotspot_user', ['username' => (string) $v->code], "voucher:{$voucherId}:remove", null, 'user', $actorId);
            }
            $db->table('vouchers')->where('id', $voucherId)->update(['status' => 'void', 'void_reason' => mb_substr($reason, 0, 255)]);
            $this->audit->record($actorId, 'voucher.voided', 'allowed', 'voucher', $voucherId, meta: ['was' => (string) $v->status]);
        });
    }

    /** @return list<array<string, mixed>> */
    public function plans(int $actorId): array
    {
        $this->authorizer->ensure($actorId, 'vouchers.view', readOnly: true);
        $db = DB::connection('tenant');
        $counts = $db->table('vouchers')->selectRaw("plan_id, SUM(status = 'unused') as unused, SUM(status = 'sold') as sold, COALESCE(SUM(CASE WHEN status = 'sold' THEN price_minor END), 0) as revenue")->groupBy('plan_id')->get()->keyBy('plan_id');

        return array_values($db->table('voucher_plans')->orderBy('name')->get()->map(fn (stdClass $p): array => [
            'id' => (int) $p->id, 'name' => (string) $p->name, 'price_minor' => (int) $p->price_minor, 'uptime_minutes' => (int) $p->uptime_minutes,
            'data_mb' => $p->data_mb === null ? null : (int) $p->data_mb, 'profile' => (string) $p->profile, 'is_active' => (bool) $p->is_active,
            'unused' => (int) ($counts->get($p->id)->unused ?? 0), 'sold' => (int) ($counts->get($p->id)->sold ?? 0), 'revenue_minor' => (int) ($counts->get($p->id)->revenue ?? 0),
        ])->all());
    }

    /**
     * Recent vouchers. Unsold codes are hidden unless the viewer may manage vouchers.
     *
     * @return list<array<string, mixed>>
     */
    public function list(int $actorId, ?string $status = null, ?int $planId = null, int $limit = 100): array
    {
        $this->authorizer->ensure($actorId, 'vouchers.view', readOnly: true);
        $secret = $this->resolver->check($actorId, 'vouchers.manage', readOnly: true)->allowed();
        $q = DB::connection('tenant')->table('vouchers')->join('voucher_plans', 'voucher_plans.id', '=', 'vouchers.plan_id')->leftJoin('users', 'users.id', '=', 'vouchers.sold_by');
        if ($status !== null && in_array($status, ['unused', 'sold', 'void'], true)) {
            $q->where('vouchers.status', $status);
        }
        if ($planId !== null) {
            $q->where('vouchers.plan_id', $planId);
        }

        return array_values($q->orderByDesc('vouchers.id')->limit(max(1, min($limit, 500)))->get(['vouchers.*', 'voucher_plans.name as plan', 'users.name as seller'])
            ->map(fn (stdClass $v): array => [
                'id' => (int) $v->id, 'code' => ($v->status === 'unused' && ! $secret) ? null : (string) $v->code, 'plan' => (string) $v->plan, 'status' => (string) $v->status,
                'price_minor' => $v->price_minor === null ? null : (int) $v->price_minor, 'sold_at' => $v->sold_at, 'seller' => $v->seller, 'note' => $v->note,
            ])->all());
    }

    private function code(): string
    {
        $out = '';
        for ($i = 0; $i < 8; $i++) {
            $out .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $out;
    }
}
