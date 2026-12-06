<?php

declare(strict_types=1);

namespace App\Domain\Reseller;

use App\Domain\Billing\Taka;
use App\Domain\Core\Customers;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\PermissionException;
use App\Domain\Service\ConnectionStateService;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * What a reseller's own people can do (docs/13 §৯). They have no staff role: the only door is a row in `reseller_users`,
 * and every call below is about that one reseller, taken from the row, never from anything the browser sends.
 */
final class ResellerPortal
{
    public function __construct(
        private readonly Resellers $resellers,
        private readonly ResellerWallet $wallet,
        private readonly Customers $customers,
        private readonly ConnectionStateService $state,
        private readonly AuditLogger $audit,
    ) {}

    /** The reseller this user belongs to, or null for everyone else (staff, customers, disabled logins). */
    public function membership(int $userId): ?stdClass
    {
        return DB::connection('tenant')->table('reseller_users')->join('resellers', 'resellers.id', '=', 'reseller_users.reseller_id')
            ->join('users', 'users.id', '=', 'reseller_users.user_id')->where('reseller_users.user_id', $userId)->where('users.status', 'active')
            ->first(['reseller_users.user_id', 'reseller_users.reseller_id', 'reseller_users.role', 'resellers.name', 'resellers.code', 'resellers.status',
                'resellers.credit_limit_minor', 'resellers.low_balance_minor', 'resellers.can_create_customer', 'resellers.can_suspend']);
    }

    /** @return array<string, mixed> */
    public function dashboard(stdClass $m): array
    {
        $id = (int) $m->reseller_id;
        $balance = $this->wallet->balance($id);
        $db = DB::connection('tenant');
        $rates = $db->table('reseller_package_rates')->join('packages', 'packages.id', '=', 'reseller_package_rates.package_id')->where('reseller_id', $id)->orderBy('packages.name')
            ->get(['packages.name', 'packages.price_minor', 'reseller_package_rates.wholesale_price_minor'])->map(fn (stdClass $r): array => (array) $r)->all();

        return [
            'reseller' => ['name' => (string) $m->name, 'code' => (string) $m->code, 'status' => (string) $m->status, 'role' => (string) $m->role,
                'credit_limit_minor' => (int) $m->credit_limit_minor, 'low_balance_minor' => (int) $m->low_balance_minor],
            'balance_minor' => $balance,
            'spendable_minor' => $balance + (int) $m->credit_limit_minor,
            'rates' => $rates,
            'connections' => $this->resellers->rechargeConnections($id),
            'topups' => $this->wallet->topups($id),
            'statement' => $this->wallet->statement($id, 30),
            'pending' => $this->pendingLines($id),
            'packages' => $this->signupPackages($id),
            'can' => ['topup' => $m->role === 'owner' && $m->status === 'active', 'recharge' => $m->status === 'active',
                'create_customer' => (bool) $m->can_create_customer && $m->status === 'active', 'suspend' => (bool) $m->can_suspend && $m->status === 'active'],
        ];
    }

    public function recharge(stdClass $m, int $connectionId): int
    {
        return $this->wallet->rechargeFor((int) $m->user_id, (int) $m->reseller_id, $connectionId);
    }

    /**
     * Signs up a new customer with one line, as the reseller's own. The line waits "pending" until the ISP switches it on after the install;
     * only packages the reseller has a rate for can be sold, so the wallet can always pay for the first recharge.
     *
     * @param  array{name: string, phone: string, address?: ?string, package_id: int, pppoe_username: string, pppoe_password: string}  $in
     * @return array{code: string, connection_id: int}
     */
    public function createCustomer(stdClass $m, array $in): array
    {
        if ($m->status !== 'active' || ! $m->can_create_customer) {
            throw new PermissionException('The ISP has not allowed this reseller to sign up customers.');
        }
        $resellerId = (int) $m->reseller_id;
        if (! DB::connection('tenant')->table('reseller_package_rates')->where('reseller_id', $resellerId)->where('package_id', $in['package_id'])->exists()) {
            throw new PermissionException('This reseller has no rate for that package.');
        }
        if (mb_strlen($in['pppoe_password']) < 6) {
            throw new PermissionException('The PPPoE password needs at least 6 characters.');
        }

        return DB::connection('tenant')->transaction(function () use ($m, $in, $resellerId): array {
            $c = $this->customers->createForReseller((int) $m->user_id, $resellerId, ['name' => $in['name'], 'phone' => $in['phone'], 'address' => $in['address'] ?? null]);
            $line = $this->customers->addConnectionForReseller((int) $m->user_id, $c['id'], $in['package_id'], $in['pppoe_username'], $in['pppoe_password']);
            $this->audit->record((int) $m->user_id, 'reseller.customer_signed_up', 'allowed', 'customer', $c['id'], meta: ['reseller_id' => $resellerId]);

            return ['code' => $c['code'], 'connection_id' => $line['id']];
        });
    }

    /** Switches one of the reseller's own lines off. The ISP's own blocks are separate and stay the ISP's. */
    public function suspend(stdClass $m, int $connectionId, string $reason): void
    {
        $this->ownLine($m, $connectionId, 'suspend');
        if (mb_strlen(trim($reason)) < 3) {
            throw new PermissionException('Give a short reason.');
        }
        if (! $this->state->addHold($connectionId, 'reseller_suspend', 'disabled', 'user', (int) $m->user_id, $reason, null, null, [], 'manual')) {
            throw new PermissionException('This line is already suspended.');
        }
        $this->audit->record((int) $m->user_id, 'reseller.line_suspended', 'allowed', 'connection', $connectionId, reason: $reason, meta: ['reseller_id' => (int) $m->reseller_id]);
    }

    public function unsuspend(stdClass $m, int $connectionId): void
    {
        $this->ownLine($m, $connectionId, 'suspend');
        if (! $this->state->clearHold($connectionId, 'reseller_suspend', (int) $m->user_id, 'manual')) {
            throw new PermissionException('This line is not suspended by the reseller.');
        }
        $this->audit->record((int) $m->user_id, 'reseller.line_unsuspended', 'allowed', 'connection', $connectionId, meta: ['reseller_id' => (int) $m->reseller_id]);
    }

    private function ownLine(stdClass $m, int $connectionId, string $ability): void
    {
        $allowed = $ability === 'suspend' ? (bool) $m->can_suspend : false;
        if ($m->status !== 'active' || ! $allowed) {
            throw new PermissionException('The ISP has not allowed this reseller to do that.');
        }
        $mine = DB::connection('tenant')->table('connections')->join('customers', 'customers.id', '=', 'connections.customer_id')
            ->where('connections.id', $connectionId)->where('customers.reseller_id', (int) $m->reseller_id)->exists();
        if (! $mine) {
            throw new PermissionException('This line does not belong to the reseller.');
        }
    }

    /** @return list<array<string, mixed>> lines the reseller signed up that the ISP has not switched on yet */
    private function pendingLines(int $resellerId): array
    {
        return array_values(DB::connection('tenant')->table('connections')->join('customers', 'customers.id', '=', 'connections.customer_id')->join('packages', 'packages.id', '=', 'connections.package_id')
            ->where('customers.reseller_id', $resellerId)->where('connections.status', 'pending')->orderByDesc('connections.id')->limit(50)
            ->get(['customers.code', 'customers.name', 'customers.phone', 'connections.pppoe_username', 'packages.name as package'])->map(fn (stdClass $r): array => (array) $r)->all());
    }

    /** @return list<array<string, mixed>> the packages this reseller may sign a customer up for */
    private function signupPackages(int $resellerId): array
    {
        return array_values(DB::connection('tenant')->table('reseller_package_rates')->join('packages', 'packages.id', '=', 'reseller_package_rates.package_id')
            ->where('reseller_package_rates.reseller_id', $resellerId)->where('packages.is_active', true)->whereNull('packages.deleted_at')->orderBy('packages.name')
            ->get(['packages.id', 'packages.name', 'packages.price_minor'])->map(fn (stdClass $r): array => (array) $r)->all());
    }

    /** Only the reseller's owner login may tell the ISP that money was sent. */
    public function requestTopup(stdClass $m, string $amountTaka, string $method, ?string $trxId, ?string $note): int
    {
        if ($m->role !== 'owner') {
            throw new PermissionException('Only the reseller owner can ask for a top-up.');
        }

        return $this->wallet->requestTopupFor((int) $m->user_id, (int) $m->reseller_id, Taka::toMinor($amountTaka), $method, $trxId, $note);
    }
}
