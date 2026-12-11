<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use Illuminate\Support\Facades\DB;

/** A standing discount for a customer (or one of their connections). Billing reads these when it builds an invoice (docs/10 §৫). */
final class Discounts
{
    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly BusinessClock $clock,
    ) {}

    /** $value is poisha for "fixed" and basis points (1000 = 10%) for "percent". */
    public function grant(int $actorId, int $customerId, string $type, int $value, string $validFrom, ?string $validTo, string $reason, ?int $connectionId = null): int
    {
        $percent = $this->assertGrantable($customerId, $type, $value, $validFrom, $validTo, $reason, $connectionId);
        // The role limit is in whole percent, rounded up so 10.5% is not slipped past a 10% limit.
        $this->authorizer->ensure($actorId, 'discounts.apply', amount: $percent);
        $db = DB::connection('tenant');
        $id = (int) $db->table('discounts')->insertGetId(['customer_id' => $customerId, 'connection_id' => $connectionId, 'type' => $type, 'value' => $value,
            'valid_from' => $validFrom, 'valid_to' => $validTo, 'reason' => mb_substr(trim($reason), 0, 255), 'approved_by' => $actorId, 'is_active' => true, 'created_at' => $this->clock->nowUtc()]);
        $this->audit->record($actorId, 'discount.granted', 'allowed', 'discount', $id, meta: ['customer_id' => $customerId, 'type' => $type, 'value' => $value, 'percent' => $percent]);

        return $id;
    }

    /**
     * Checks the request itself, without asking whether anyone may grant it.
     *
     * @return int how big it is, in whole percent of the price, which is what a role's limit is measured in
     */
    public function assertGrantable(int $customerId, string $type, int $value, string $validFrom, ?string $validTo, string $reason, ?int $connectionId = null): int
    {
        if (! in_array($type, ['fixed', 'percent'], true) || $value <= 0 || ($type === 'percent' && $value > 10000)) {
            throw new PermissionException('A discount is a fixed amount, or a percentage up to 100%.');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $validFrom) !== 1 || ($validTo !== null && ($validTo < $validFrom))) {
            throw new PermissionException('Give a valid start date, and an end date that is not before it.');
        }
        if (trim($reason) === '') {
            throw new PermissionException('Say why the discount is given.');
        }
        $db = DB::connection('tenant');
        $db->table('customers')->where('id', $customerId)->first() ?? throw new PermissionException('Unknown customer.');
        if ($connectionId !== null && ! $db->table('connections')->where('id', $connectionId)->where('customer_id', $customerId)->exists()) {
            throw new PermissionException('That connection does not belong to this customer.');
        }
        if ($type === 'percent') {
            return intdiv($value + 99, 100);
        }
        // A fixed amount is judged by what share of the monthly price it is; with no price to compare to it counts as the whole price.
        $q = $db->table('connections')->join('packages', 'packages.id', '=', 'connections.package_id')->where('connections.customer_id', $customerId);
        if ($connectionId !== null) {
            $q->where('connections.id', $connectionId);
        }
        $price = (int) $q->max('packages.price_minor');

        return $price <= 0 ? 100 : min(100, intdiv($value * 100 + $price - 1, $price));
    }

    /** @return list<array<string, mixed>> */
    public function list(int $actorId, int $limit = 200): array
    {
        $this->authorizer->ensure($actorId, 'discounts.apply', readOnly: true);
        $today = $this->clock->today()->toDateString();

        return array_values(DB::connection('tenant')->table('discounts')->join('customers', 'customers.id', '=', 'discounts.customer_id')->leftJoin('users', 'users.id', '=', 'discounts.approved_by')
            ->orderByDesc('discounts.id')->limit(max(1, min($limit, 500)))->get(['discounts.*', 'customers.code', 'customers.name', 'users.name as approver'])
            ->map(fn (\stdClass $d): array => [
                'id' => (int) $d->id, 'customer' => "{$d->name} ({$d->code})", 'connection_id' => $d->connection_id === null ? null : (int) $d->connection_id, 'type' => (string) $d->type, 'value' => (int) $d->value,
                'valid_from' => (string) $d->valid_from, 'valid_to' => $d->valid_to, 'reason' => (string) $d->reason, 'approver' => $d->approver,
                'state' => ! $d->is_active ? 'stopped' : ((string) $d->valid_from > $today ? 'scheduled' : ($d->valid_to !== null && (string) $d->valid_to < $today ? 'ended' : 'running')),
            ])->all());
    }

    public function stop(int $actorId, int $discountId): void
    {
        $this->authorizer->ensure($actorId, 'discounts.apply');
        if (DB::connection('tenant')->table('discounts')->where('id', $discountId)->update(['is_active' => false]) === 0) {
            throw new PermissionException('Unknown discount.');
        }
        $this->audit->record($actorId, 'discount.stopped', 'allowed', 'discount', $discountId);
    }
}
