<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use App\Domain\Core\NumberSequences;
use App\Domain\Events\Dto\EventData;
use App\Domain\Events\EventPublisher;
use App\Domain\Ledger\Dto\JournalData;
use App\Domain\Ledger\Dto\JournalLineData as L;
use App\Domain\Ledger\LedgerService;
use App\Domain\Ledger\Money;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use App\Domain\Settings\SettingsResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * "No bill, payment extends validity" (docs/10 §২০): money sits in the wallet, a recharge spends it and moves expires_on.
 * Always runs inside the payment's own transaction when triggered by a payment.
 */
final class Recharges
{
    public function __construct(
        private readonly LedgerService $ledger,
        private readonly SettingsResolver $settings,
        private readonly NumberSequences $numbers,
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly EventPublisher $events,
        private readonly BusinessClock $clock,
        private readonly Wallets $wallets,
    ) {}

    /** @return array{price: int, vat: int, net: int, total: int} for one month at today's package price */
    public function quote(int $connectionId, ?CarbonImmutable $today = null): array
    {
        $today ??= $this->clock->today();
        $conn = DB::connection('tenant')->table('connections')->where('id', $connectionId)->first() ?? throw new PermissionException('Unknown connection.');
        $package = DB::connection('tenant')->table('packages')->where('id', $conn->package_id)->first() ?? throw new PermissionException('Package missing.');
        $price = $this->priceOn((int) $package->id, $today, (int) $package->price_minor);
        $policy = BillingPolicy::resolve($this->settings, $today);
        $v = (bool) $package->vat_applicable ? Pricing::vat($price, $policy) : ['vat' => 0, 'net' => $price];
        $inclusive = $policy->vatMode === 'inclusive';

        return ['price' => $price, 'vat' => $v['vat'], 'net' => $inclusive ? $price - $v['vat'] : $price, 'total' => $inclusive ? $price : $price + $v['vat']];
    }

    /** Staff presses [Recharge]: spends the customer's wallet on this connection. */
    public function rechargeNow(int $actorId, int $connectionId): int
    {
        $this->authorizer->ensure($actorId, 'recharge.apply');

        return DB::connection('tenant')->transaction(function () use ($actorId, $connectionId): int {
            $conn = DB::connection('tenant')->table('connections')->where('id', $connectionId)->first() ?? throw new PermissionException('Unknown connection.');
            DB::connection('tenant')->table('customers')->where('id', $conn->customer_id)->lockForUpdate()->first();
            $id = $this->apply($connectionId, null, 'manual', $actorId);
            if ($id === null) {
                $q = $this->quote($connectionId);
                throw new PermissionException(__('The wallet has ৳:have but a recharge needs ৳:need.', ['have' => intdiv($this->wallets->balance((int) $conn->customer_id), 100), 'need' => intdiv($q['total'], 100)]));
            }
            $this->audit->record($actorId, 'recharge.applied', 'allowed', 'connection', $connectionId, meta: ['recharge_id' => $id]);

            return $id;
        });
    }

    /** After a payment: recharge the customer's recharge-type connections from the wallet. @return int recharges made */
    public function autoApply(int $customerId, ?int $targetConnectionId, ?int $paymentId): int
    {
        if ($this->settings->get('recharge.auto_apply') !== 'on_payment') {
            return 0;
        }
        $rows = DB::connection('tenant')->table('connections')->where('customer_id', $customerId)->where('billing_type', 'recharge')->where('status', 'active')->get()
            ->sortBy(fn ($c): string => ($targetConnectionId === (int) $c->id ? '0' : ($c->service_level !== 'full' ? '1' : '2')).str_pad((string) ($c->expires_on ?? '0000-00-00'), 10, '0').str_pad((string) $c->id, 12, '0', STR_PAD_LEFT))
            ->values();
        $n = 0;
        foreach ($rows as $c) {
            if ($this->apply((int) $c->id, $paymentId, 'wallet', null) !== null) {
                $n++;
            }
        }

        return $n;
    }

    /** @return int|null the recharge id, or null when the wallet cannot pay for even one period */
    public function apply(int $connectionId, ?int $paymentId, string $source, ?int $actorId, ?int $resellerId = null, int $wholesaleMinor = 0): ?int
    {
        $db = DB::connection('tenant');
        $today = $this->clock->today();
        $conn = $db->table('connections')->where('id', $connectionId)->lockForUpdate()->first() ?? throw new PermissionException('Unknown connection.');
        if ($conn->billing_type !== 'recharge' || $conn->status !== 'active') {
            throw new PermissionException('Only an active recharge connection can be recharged.');
        }
        $quote = $this->quote($connectionId, $today);
        if ($quote['total'] <= 0) {
            return null;
        }
        if ($resellerId !== null) {
            // A reseller pays the ISP's wholesale price from the reseller wallet, one month at a time; the customer's own wallet is not touched.
            // VAT on a reseller sale (whose price, whose invoice) waits for the accountant's decision, so a VAT package is refused here.
            if ($quote['vat'] > 0) {
                throw new PermissionException('Reseller recharge is not available for a package that carries VAT yet.');
            }
            if ($wholesaleMinor <= 0) {
                throw new PermissionException('This reseller has no wholesale rate for the package.');
            }
            $months = 1;
        } else {
            $wallet = $this->wallets->balance((int) $conn->customer_id);
            $months = $this->settings->bool('validity.allow_multi_period') ? min(intdiv($wallet, $quote['total']), $this->settings->int('validity.max_advance_months')) : min(1, intdiv($wallet, $quote['total']));
            if ($months < 1) {
                return null;
            }
        }

        $expires = $conn->expires_on === null ? null : CarbonImmutable::parse((string) $conn->expires_on);
        $active = $expires !== null && $conn->service_level === 'full';
        $from = $this->settings->get('validity.extend_from');
        $renewal = $expires !== null && ($from === 'current_expiry' || ($from === 'current_expiry_if_active' && $active));
        if ($renewal) {
            $anchor = (int) ($conn->validity_anchor_day ?? $expires->day);
            $periodStart = $expires->addDay();
            $newExpiry = Cycle::addMonths($expires, $months, $anchor);
        } else {
            $anchor = $today->day;
            $periodStart = $today;
            $newExpiry = Cycle::addMonths($today, $months, $anchor);
            if ($expires !== null && $expires->lessThan($today) && $this->settings->bool('validity.charge_served_lapse_days')) {
                // lines stayed up during grace/promise; those days are paid for, not free (docs/10 §২০.৪)
                $served = min($this->settings->int('suspend.grace_days'), Cycle::daysInclusive($expires->addDay(), $today) - 1);
                $newExpiry = $newExpiry->subDays(max(0, $served));
            }
        }
        $ceiling = Cycle::addMonths($today, $this->settings->int('validity.max_advance_months') + 1, $today->day);
        if ($newExpiry->greaterThan($ceiling)) {
            return null; // already paid far enough ahead
        }

        $key = "conn:{$connectionId}:{$periodStart->toDateString()}";
        if ($db->table('recharges')->where('active_recharge_key', $key)->exists()) {
            throw new PermissionException('This period has already been recharged.');
        }
        $policy = BillingPolicy::resolve($this->settings, $today);
        $unit = $resellerId === null ? $quote['net'] : $wholesaleMinor; // what the ISP earns per month
        $total = $resellerId === null ? $quote['total'] * $months : $wholesaleMinor;
        $vat = $resellerId === null ? $quote['vat'] * $months : 0;
        $net = $resellerId === null ? $quote['net'] * $months : $wholesaleMinor;
        $id = (int) $db->table('recharges')->insertGetId([
            'reseller_id' => $resellerId, 'retail_minor' => $resellerId === null ? null : $quote['total'],
            'connection_id' => $connectionId, 'customer_id' => $conn->customer_id, 'package_id' => $conn->package_id, 'payment_id' => $paymentId,
            'period_start' => $periodStart->toDateString(), 'period_end' => $newExpiry->toDateString(), 'previous_expires_on' => $expires?->toDateString(),
            'months' => $months, 'price_minor' => $net, 'vat_minor' => $vat, 'total_minor' => $total, 'receipt_no' => $this->numbers->next('receipt'),
            'source' => $source, 'policy_snapshot' => json_encode($policy->snapshot(), JSON_THROW_ON_ERROR), 'recharge_key' => $key,
            'created_by' => $actorId, 'created_at' => $this->clock->nowUtc(),
        ]);

        // Month 1 is earned now if its service has started; later months wait in UNEARNED_REVENUE (docs/10 §৮.১).
        $direct = 0;
        $deferred = [];
        for ($i = 0; $i < $months; $i++) {
            $start = $i === 0 ? $periodStart : Cycle::addMonths($periodStart, $i, $anchor);
            if ($policy->revenueRecognition !== 'service_period' || $start->lessThanOrEqualTo($today)) {
                $direct += $unit;
            } else {
                $deferred[$start->toDateString()] = $unit;
            }
        }
        $lines = [$resellerId === null
            ? L::debit('CUSTOMER_WALLET', Money::ofMinor($total), 'customer', (int) $conn->customer_id, $connectionId)
            : L::debit('RESELLER_WALLET', Money::ofMinor($total), 'reseller', $resellerId, $connectionId)];
        if ($direct > 0) {
            $lines[] = L::credit('REVENUE_SUBSCRIPTION', Money::ofMinor($direct));
        }
        if ($deferred !== []) {
            $lines[] = L::credit('UNEARNED_REVENUE', Money::ofMinor(array_sum($deferred)));
        }
        if ($vat > 0) {
            $lines[] = L::credit('VAT_PAYABLE', Money::ofMinor($vat));
        }
        $jid = $this->ledger->post(new JournalData('invoice', $today, "recharge:{$id}", $lines, 'recharge', $id, null, $actorId))->id;
        $db->table('recharges')->where('id', $id)->update(['journal_id' => $jid]);
        foreach ($deferred as $date => $amount) {
            $db->table('revenue_schedule')->insert(['source_type' => 'recharge', 'source_id' => $id, 'customer_id' => $conn->customer_id, 'recognize_on' => $date, 'amount_minor' => $amount, 'discount_minor' => 0]);
        }
        $db->table('connections')->where('id', $connectionId)->update([
            'expires_on' => $newExpiry->toDateString(), 'paid_until' => $newExpiry->toDateString(), 'validity_anchor_day' => $anchor,
            'valid_from' => $conn->valid_from ?? $periodStart->toDateString(), 'updated_at' => $this->clock->nowUtc(),
        ]);
        $this->events->publish(new EventData('RechargeApplied', 'connection', $connectionId, ['connection_id' => $connectionId, 'period_end' => $newExpiry->toDateString(), 'total_minor' => $total]));

        return $id;
    }

    /** Undo a recharge (its payment was reversed). The expiry only rolls back if nothing moved it since. */
    public function reverse(int $rechargeId, ?int $actorId, string $reason): void
    {
        $db = DB::connection('tenant');
        $r = $db->table('recharges')->where('id', $rechargeId)->lockForUpdate()->first() ?? throw new PermissionException('Unknown recharge.');
        if ($r->reversed_at !== null) {
            return;
        }
        $now = $this->clock->nowUtc();
        foreach ($db->table('revenue_schedule')->where('source_type', 'recharge')->where('source_id', $rechargeId)->whereNotNull('recognized_at')->whereNull('cancelled_at')->get() as $row) {
            $this->ledger->reverseById((int) $row->journal_id, "recognize-void:{$row->id}", $reason, $actorId);
        }
        $db->table('revenue_schedule')->where('source_type', 'recharge')->where('source_id', $rechargeId)->update(['cancelled_at' => $now]);
        $this->ledger->reverseById((int) $r->journal_id, "recharge-void:{$rechargeId}", $reason, $actorId);
        $db->table('recharges')->where('id', $rechargeId)->update(['reversed_at' => $now]);
        $conn = $db->table('connections')->where('id', $r->connection_id)->lockForUpdate()->first();
        if ($conn !== null && (string) $conn->expires_on === (string) $r->period_end) {
            $db->table('connections')->where('id', $r->connection_id)->update(['expires_on' => $r->previous_expires_on, 'paid_until' => $r->previous_expires_on, 'updated_at' => $now]);
        }
    }

    private function priceOn(int $packageId, CarbonImmutable $on, int $fallback): int
    {
        $row = DB::connection('tenant')->table('package_prices')->where('package_id', $packageId)->where('effective_from', '<=', $on->toDateString())
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $on->toDateString()))->orderByDesc('effective_from')->first();

        return $row === null ? $fallback : (int) $row->price_minor;
    }
}
