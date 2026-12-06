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
        if (! in_array($type, ['fixed', 'percent'], true) || $value <= 0 || ($type === 'percent' && $value > 10000)) {
            throw new PermissionException('A discount is a fixed amount, or a percentage up to 100%.');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $validFrom) !== 1 || ($validTo !== null && ($validTo < $validFrom))) {
            throw new PermissionException('Give a valid start date, and an end date that is not before it.');
        }
        // The role limit is in whole percent; a fixed amount is judged by the same permission without a percentage.
        $this->authorizer->ensure($actorId, 'discounts.apply', amount: $type === 'percent' ? intdiv($value, 100) : 0);
        $db = DB::connection('tenant');
        $db->table('customers')->where('id', $customerId)->first() ?? throw new PermissionException('Unknown customer.');
        if ($connectionId !== null && ! $db->table('connections')->where('id', $connectionId)->where('customer_id', $customerId)->exists()) {
            throw new PermissionException('That connection does not belong to this customer.');
        }
        $id = (int) $db->table('discounts')->insertGetId(['customer_id' => $customerId, 'connection_id' => $connectionId, 'type' => $type, 'value' => $value,
            'valid_from' => $validFrom, 'valid_to' => $validTo, 'reason' => mb_substr($reason, 0, 255), 'approved_by' => $actorId, 'is_active' => true, 'created_at' => $this->clock->nowUtc()]);
        $this->audit->record($actorId, 'discount.granted', 'allowed', 'discount', $id, meta: ['customer_id' => $customerId, 'type' => $type, 'value' => $value]);

        return $id;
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
