<?php

declare(strict_types=1);

namespace App\Domain\Reseller;

use App\Domain\Billing\BusinessClock;
use App\Domain\Core\NumberSequences;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use Illuminate\Support\Facades\DB;
use stdClass;

/** Resellers, what they pay per package, and which customers are theirs (docs/10 §১১, agent model). */
final class Resellers
{
    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly NumberSequences $numbers,
        private readonly ResellerWallet $wallet,
        private readonly ResellerLogins $logins,
        private readonly BusinessClock $clock,
    ) {}

    /** @return list<array<string, mixed>> */
    public function list(int $actorId): array
    {
        $this->authorizer->ensure($actorId, 'resellers.view', readOnly: true);
        $db = DB::connection('tenant');
        $customers = $db->table('customers')->whereNotNull('reseller_id')->selectRaw('reseller_id, count(*) as n')->groupBy('reseller_id')->pluck('n', 'reseller_id');

        return array_values($db->table('resellers')->orderBy('name')->get()->map(fn (stdClass $r): array => [
            'id' => (int) $r->id, 'code' => (string) $r->code, 'name' => (string) $r->name, 'status' => (string) $r->status, 'phone' => $r->phone,
            'balance_minor' => $this->wallet->balance((int) $r->id), 'credit_limit_minor' => (int) $r->credit_limit_minor, 'customers' => (int) ($customers[$r->id] ?? 0),
        ])->all());
    }

    /** @param array{name: string, phone?: ?string, email?: ?string, address?: ?string, credit_limit_minor?: int, low_balance_minor?: int, note?: ?string, can_create_customer?: bool, can_suspend?: bool} $in */
    public function create(int $actorId, array $in): int
    {
        $this->authorizer->ensure($actorId, 'resellers.manage');
        $this->checkAmounts($in);
        $now = $this->clock->nowUtc();
        $id = (int) DB::connection('tenant')->transaction(function () use ($in, $now): int {
            $id = (int) DB::connection('tenant')->table('resellers')->insertGetId([
                'code' => $this->numbers->next('reseller'), 'name' => trim($in['name']), 'phone' => $in['phone'] ?? null, 'email' => $in['email'] ?? null, 'address' => $in['address'] ?? null,
                'credit_limit_minor' => $in['credit_limit_minor'] ?? 0, 'low_balance_minor' => $in['low_balance_minor'] ?? 0,
                'can_create_customer' => $in['can_create_customer'] ?? false, 'can_suspend' => $in['can_suspend'] ?? false, 'note' => $in['note'] ?? null, 'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::connection('tenant')->table('resellers')->where('id', $id)->update(['path' => "/{$id}/"]);

            return $id;
        });
        $this->audit->record($actorId, 'reseller.created', 'allowed', 'reseller', $id, meta: ['name' => $in['name']]);

        return $id;
    }

    /** @param array{name?: string, phone?: ?string, email?: ?string, address?: ?string, credit_limit_minor?: int, low_balance_minor?: int, note?: ?string, status?: string, can_create_customer?: bool, can_suspend?: bool} $in */
    public function update(int $actorId, int $id, array $in): void
    {
        $this->authorizer->ensure($actorId, 'resellers.manage');
        $this->checkAmounts($in);
        if (isset($in['status']) && ! in_array($in['status'], ['active', 'suspended'], true)) {
            throw new PermissionException('Status must be active or suspended.');
        }
        $this->find($id);
        DB::connection('tenant')->table('resellers')->where('id', $id)->update($in + ['updated_at' => $this->clock->nowUtc()]);
        $this->audit->record($actorId, 'reseller.updated', 'allowed', 'reseller', $id, meta: ['fields' => implode(',', array_keys($in))]);
    }

    public function setRate(int $actorId, int $resellerId, int $packageId, int $wholesaleMinor): void
    {
        $this->authorizer->ensure($actorId, 'resellers.manage');
        $this->find($resellerId);
        $package = DB::connection('tenant')->table('packages')->where('id', $packageId)->first() ?? throw new PermissionException('Unknown package.');
        if ($wholesaleMinor <= 0 || $wholesaleMinor > (int) $package->price_minor) {
            throw new PermissionException('The wholesale price must be more than zero and not above the package price.');
        }
        $now = $this->clock->nowUtc();
        DB::connection('tenant')->table('reseller_package_rates')->updateOrInsert(['reseller_id' => $resellerId, 'package_id' => $packageId],
            ['wholesale_price_minor' => $wholesaleMinor, 'updated_at' => $now, 'created_at' => $now]);
        $this->audit->record($actorId, 'reseller.rate_set', 'allowed', 'reseller', $resellerId, meta: ['package_id' => $packageId, 'wholesale_minor' => $wholesaleMinor]);
    }

    public function removeRate(int $actorId, int $resellerId, int $packageId): void
    {
        $this->authorizer->ensure($actorId, 'resellers.manage');
        DB::connection('tenant')->table('reseller_package_rates')->where('reseller_id', $resellerId)->where('package_id', $packageId)->delete();
        $this->audit->record($actorId, 'reseller.rate_removed', 'allowed', 'reseller', $resellerId, meta: ['package_id' => $packageId]);
    }

    /**
     * Makes these customers the reseller's. A customer who already belongs to another reseller is not moved silently.
     *
     * @param  list<string>  $codes  customer codes
     * @return array{assigned: int, skipped: list<string>}
     */
    public function assign(int $actorId, int $resellerId, array $codes): array
    {
        $this->authorizer->ensure($actorId, 'resellers.manage');
        $this->find($resellerId);
        $db = DB::connection('tenant');
        $assigned = 0;
        $skipped = [];
        foreach (array_unique(array_filter(array_map('trim', $codes))) as $code) {
            $c = $db->table('customers')->where('code', $code)->first();
            if ($c === null || ($c->reseller_id !== null && (int) $c->reseller_id !== $resellerId)) {
                $skipped[] = $code;

                continue;
            }
            $db->table('customers')->where('id', $c->id)->update(['reseller_id' => $resellerId]);
            $assigned++;
        }
        $this->audit->record($actorId, 'reseller.customers_assigned', 'allowed', 'reseller', $resellerId, meta: ['assigned' => $assigned, 'skipped' => count($skipped)]);

        return ['assigned' => $assigned, 'skipped' => $skipped];
    }

    public function release(int $actorId, int $resellerId, int $customerId): void
    {
        $this->authorizer->ensure($actorId, 'resellers.manage');
        DB::connection('tenant')->table('customers')->where('id', $customerId)->where('reseller_id', $resellerId)->update(['reseller_id' => null]);
        $this->audit->record($actorId, 'reseller.customer_released', 'allowed', 'reseller', $resellerId, meta: ['customer_id' => $customerId]);
    }

    /** @return array<string, mixed> */
    public function show(int $actorId, int $id): array
    {
        $this->authorizer->ensure($actorId, 'resellers.view', readOnly: true);
        $r = $this->find($id);
        $db = DB::connection('tenant');
        $rates = $db->table('reseller_package_rates')->join('packages', 'packages.id', '=', 'reseller_package_rates.package_id')->where('reseller_id', $id)->orderBy('packages.name')
            ->get(['packages.id as package_id', 'packages.name', 'packages.price_minor', 'reseller_package_rates.wholesale_price_minor'])->map(fn (stdClass $x): array => (array) $x)->all();

        return [
            'reseller' => ['id' => (int) $r->id, 'code' => (string) $r->code, 'name' => (string) $r->name, 'status' => (string) $r->status, 'phone' => $r->phone, 'email' => $r->email,
                'address' => $r->address, 'credit_limit_minor' => (int) $r->credit_limit_minor, 'low_balance_minor' => (int) $r->low_balance_minor, 'note' => $r->note,
                'can_create_customer' => (bool) $r->can_create_customer, 'can_suspend' => (bool) $r->can_suspend],
            'balance_minor' => $this->wallet->balance($id),
            'rates' => $rates,
            'packages' => $db->table('packages')->where('is_active', true)->orderBy('name')->get(['id', 'name', 'price_minor'])->map(fn (stdClass $p): array => (array) $p)->all(),
            'connections' => $this->rechargeConnections($id),
            'logins' => $this->logins->list($actorId, $id),
            'topups' => $this->wallet->topups($id),
            'statement' => $this->wallet->statement($id),
            'money_accounts' => $db->table('money_accounts')->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name'])->map(fn (stdClass $m): array => (array) $m)->all(),
        ];
    }

    /**
     * The reseller's recharge-type lines with what each costs the reseller. No permission check: staff pages and the portal both call it
     * after their own check, and it only ever reads this one reseller's customers.
     *
     * @return list<array<string, mixed>>
     */
    public function rechargeConnections(int $resellerId): array
    {
        $db = DB::connection('tenant');
        $rateByPackage = $db->table('reseller_package_rates')->where('reseller_id', $resellerId)->pluck('wholesale_price_minor', 'package_id');
        $held = $db->table('connection_holds')->join('connections', 'connections.id', '=', 'connection_holds.connection_id')->join('customers', 'customers.id', '=', 'connections.customer_id')
            ->where('customers.reseller_id', $resellerId)->where('connection_holds.reason_code', 'reseller_suspend')->whereNull('connection_holds.cleared_at')->pluck('connection_holds.connection_id', 'connection_holds.connection_id');

        return array_values($db->table('connections')->join('customers', 'customers.id', '=', 'connections.customer_id')->join('packages', 'packages.id', '=', 'connections.package_id')
            ->where('customers.reseller_id', $resellerId)->where('connections.status', 'active')->where('connections.billing_type', 'recharge')->orderBy('connections.expires_on')->limit(200)
            ->get(['connections.id', 'customers.code', 'customers.name', 'connections.pppoe_username', 'connections.expires_on', 'connections.service_level', 'connections.package_id', 'packages.name as package', 'packages.price_minor'])
            ->map(fn (stdClass $c): array => (array) $c + ['wholesale_minor' => $rateByPackage[$c->package_id] ?? null, 'suspended' => isset($held[$c->id])])->all());
    }

    private function find(int $id): stdClass
    {
        return DB::connection('tenant')->table('resellers')->where('id', $id)->first() ?? throw new PermissionException('Unknown reseller.');
    }

    /** @param array<string, mixed> $in */
    private function checkAmounts(array $in): void
    {
        foreach (['credit_limit_minor', 'low_balance_minor'] as $k) {
            if (isset($in[$k]) && ((int) $in[$k] < 0 || (int) $in[$k] > 100_000_000_00)) {
                throw new PermissionException('Amounts cannot be negative or absurdly large.');
            }
        }
        if (isset($in['name']) && mb_strlen(trim((string) $in['name'])) < 2) {
            throw new PermissionException('The reseller needs a name.');
        }
    }
}
