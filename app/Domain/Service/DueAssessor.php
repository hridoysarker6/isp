<?php

declare(strict_types=1);

namespace App\Domain\Service;

use App\Domain\Billing\BusinessClock;
use App\Domain\Settings\ScopeContext;
use App\Domain\Settings\ScopeType;
use App\Domain\Settings\SettingsResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Answers one question per connection: is it behind on paying, by how much, and since when? (docs/10 §৯)
 * It only reads. Holds are added and removed by the callers, through ConnectionStateService.
 */
final class DueAssessor
{
    public function __construct(
        private readonly SettingsResolver $settings,
        private readonly BusinessClock $clock,
    ) {}

    /**
     * `since` is the first day the line may be limited (null when nothing is overdue); `upcoming` is the first day it would be, if that is still ahead.
     *
     * @return array{reason: string, overdue_minor: int, since: ?CarbonImmutable, upcoming: ?CarbonImmutable}
     */
    public function assess(stdClass $conn, ?CarbonImmutable $today = null): array
    {
        $today ??= $this->clock->today();
        $grace = $this->graceDays($conn);
        $db = DB::connection('tenant');

        if ($conn->billing_type === 'recharge') {
            if ($conn->expires_on === null) {
                return ['reason' => 'validity_expired', 'overdue_minor' => 0, 'since' => null, 'upcoming' => null];
            }
            $last = CarbonImmutable::parse((string) $conn->expires_on, 'UTC')->addDays($grace); // last day the line is still served
            $expired = $last < $today;

            return ['reason' => 'validity_expired', 'overdue_minor' => 0, 'since' => $expired ? $last->addDay() : null, 'upcoming' => $expired ? null : $last->addDay()];
        }

        $rows = $db->table('invoices')->where('connection_id', $conn->id)->whereIn('status', ['issued', 'partial'])->get(['due_date', 'total_minor', 'paid_minor', 'credited_minor', 'written_off_minor']);
        $overdue = 0;
        $oldest = null;
        $nextDue = null;
        foreach ($rows as $inv) {
            $open = (int) $inv->total_minor - (int) $inv->paid_minor - (int) $inv->credited_minor - (int) $inv->written_off_minor;
            if ($open <= 0) {
                continue;
            }
            $firstLimitedDay = CarbonImmutable::parse((string) $inv->due_date, 'UTC')->addDays($grace + 1);
            if ($firstLimitedDay <= $today) {
                $overdue += $open;
                $oldest = $oldest === null || $firstLimitedDay < $oldest ? $firstLimitedDay : $oldest;
            } else {
                $nextDue = $nextDue === null || $firstLimitedDay < $nextDue ? $firstLimitedDay : $nextDue;
            }
        }

        return ['reason' => 'billing_overdue', 'overdue_minor' => $overdue, 'since' => $overdue > 0 ? $oldest : null, 'upcoming' => $nextDue];
    }

    public function graceDays(stdClass $conn): int
    {
        return $this->settings->int('suspend.grace_days', $this->scope($conn));
    }

    public function scope(stdClass $conn): ScopeContext
    {
        $customer = DB::connection('tenant')->table('customers')->where('id', $conn->customer_id)->first(['reseller_id', 'pop_id']);

        return ScopeContext::tenant()->with(ScopeType::Connection, (int) $conn->id)->with(ScopeType::Customer, (int) $conn->customer_id)
            ->with(ScopeType::Package, (int) $conn->package_id)->with(ScopeType::Reseller, $customer?->reseller_id === null ? null : (int) $customer->reseller_id)
            ->with(ScopeType::Pop, $conn->pop_id === null ? null : (int) $conn->pop_id);
    }
}
