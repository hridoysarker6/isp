<?php

declare(strict_types=1);

namespace App\Domain\Service;

use App\Domain\Billing\BillingPolicy;
use App\Domain\Billing\BusinessClock;
use App\Domain\Billing\Cycle;
use App\Domain\Billing\InvoiceService;
use App\Domain\Billing\Pricing;
use App\Domain\Network\NetworkCommands;
use App\Domain\Network\NetworkSync;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use App\Domain\Permissions\ScopedQuery;
use App\Domain\Settings\SettingsResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Moving a customer to another package (docs/10 §১০): right now, with a one-off adjustment for the rest of the
 * period, or from the start of the next period. The two are different jobs at different times, so a downgrade
 * never takes the customer's paid speed away early.
 */
final class PackageChanges
{
    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly ScopedQuery $scoped,
        private readonly SettingsResolver $settings,
        private readonly InvoiceService $invoices,
        private readonly NetworkCommands $commands,
        private readonly DueAssessor $assessor,
        private readonly BusinessClock $clock,
    ) {}

    /**
     * What it would cost, without doing it.
     *
     * @return array{mode: string, from: string, to: string, adjustment_minor: int, effective_on: string, note: string}
     */
    public function quote(int $actorId, int $connectionId, int $toPackageId, string $mode): array
    {
        $conn = $this->connection($actorId, $connectionId);

        return $this->plan($conn, $toPackageId, $mode);
    }

    /**
     * @return array{mode: string, from: string, to: string, adjustment_minor: int, effective_on: string, note: string}
     */
    public function change(int $actorId, int $connectionId, int $toPackageId, string $mode): array
    {
        $conn = $this->connection($actorId, $connectionId);
        $plan = $this->plan($conn, $toPackageId, $mode);
        $db = DB::connection('tenant');

        return $db->transaction(function () use ($actorId, $conn, $toPackageId, $mode, $plan, $db): array {
            if ($mode === 'next_cycle') {
                $db->table('scheduled_package_changes')->where('connection_id', $conn->id)->where('status', 'scheduled')->whereNull('priced_invoice_id')->update(['status' => 'cancelled']);
                $db->table('scheduled_package_changes')->insert(['connection_id' => $conn->id, 'from_package_id' => $conn->package_id, 'to_package_id' => $toPackageId,
                    'effective_on' => $plan['effective_on'], 'created_by' => $actorId, 'created_at' => $this->clock->nowUtc()]);
                $this->audit->record($actorId, 'connection.package_change_scheduled', 'allowed', 'connection', (int) $conn->id, meta: ['to' => $toPackageId, 'effective_on' => $plan['effective_on']]);

                return $plan;
            }
            $this->switchTo($conn, $toPackageId, $actorId);
            if ($plan['adjustment_minor'] > 0) {
                $name = (string) $db->table('packages')->where('id', $toPackageId)->value('name');
                $this->invoices->issueManual($actorId, (int) $conn->customer_id, "Package change to {$name}", $plan['adjustment_minor'], (int) $conn->id);
            }

            return $plan;
        });
    }

    /** Takes back a scheduled change that has not been priced into an invoice yet. */
    public function cancelScheduled(int $actorId, int $changeId): void
    {
        $row = DB::connection('tenant')->table('scheduled_package_changes')->where('id', $changeId)->where('status', 'scheduled')->first() ?? throw new PermissionException('No such scheduled change.');
        $this->connection($actorId, (int) $row->connection_id);
        if ($row->priced_invoice_id !== null) {
            throw new PermissionException('This change is already on an invoice; adjust that invoice with a credit note instead.');
        }
        DB::connection('tenant')->table('scheduled_package_changes')->where('id', $changeId)->update(['status' => 'cancelled']);
        $this->audit->record($actorId, 'connection.package_change_cancelled', 'allowed', 'connection', (int) $row->connection_id);
    }

    /** Daily: scheduled changes whose day has come. @return int applied */
    public function applyScheduled(): int
    {
        $db = DB::connection('tenant');
        $n = 0;
        foreach ($db->table('scheduled_package_changes')->where('status', 'scheduled')->where('effective_on', '<=', $this->clock->today()->toDateString())->orderBy('id')->get() as $row) {
            $db->transaction(function () use ($row, $db, &$n): void {
                $conn = $db->table('connections')->where('id', $row->connection_id)->lockForUpdate()->first();
                if ($conn !== null && $conn->status !== 'terminated') {
                    $this->switchTo($conn, (int) $row->to_package_id, null);
                    $n++;
                }
                $db->table('scheduled_package_changes')->where('id', $row->id)->update(['status' => 'applied', 'applied_at' => $this->clock->nowUtc()]);
            });
        }

        return $n;
    }

    /** @return array<int, array<string, mixed>> */
    public function scheduledFor(int $connectionId): array
    {
        return DB::connection('tenant')->table('scheduled_package_changes')->where('connection_id', $connectionId)->where('status', 'scheduled')->get()
            ->map(fn (stdClass $r): array => (array) $r)->all();
    }

    private function switchTo(stdClass $conn, int $toPackageId, ?int $actorId): void
    {
        $db = DB::connection('tenant');
        $from = (int) $conn->package_id;
        $db->table('connections')->where('id', $conn->id)->update(['package_id' => $toPackageId, 'updated_at' => $this->clock->nowUtc()]);
        $db->table('connection_events')->insert(['connection_id' => $conn->id, 'type' => 'package_changed', 'actor_id' => $actorId, 'reason' => "{$from} -> {$toPackageId}", 'trigger' => 'package', 'created_at' => $this->clock->nowUtc()]);
        $this->audit->record($actorId, 'connection.package_changed', 'allowed', 'connection', (int) $conn->id, meta: ['from' => $from, 'to' => $toPackageId]);
        // A limited line keeps its restricted profile; the new profile is applied when it goes back to full.
        if ($conn->router_id !== null && $conn->pppoe_username !== null && $conn->service_level === ServiceStateResolver::FULL && in_array($conn->status, ['active'], true)) {
            $code = (string) $db->table('packages')->where('id', $toPackageId)->value('code');
            $stamp = $this->clock->nowUtc();
            $key = "pkg:{$conn->id}:".md5($stamp.$toPackageId);
            $this->commands->enqueue((int) $conn->router_id, 'set_profile', ['username' => $conn->pppoe_username, 'profile' => NetworkSync::profileName($code)], $key.':profile', (int) $conn->id);
            $this->commands->enqueue((int) $conn->router_id, 'disconnect_session', ['username' => $conn->pppoe_username], $key.':kick', (int) $conn->id);
        }
    }

    /** @return array{mode: string, from: string, to: string, adjustment_minor: int, effective_on: string, note: string} */
    private function plan(stdClass $conn, int $toPackageId, string $mode): array
    {
        $allowed = (string) $this->settings->get('package_change.modes_allowed');
        if (! in_array($mode, ['immediate', 'next_cycle'], true) || ($allowed !== 'both' && $allowed !== $mode)) {
            throw new PermissionException('That kind of package change is not allowed.');
        }
        if ($conn->status === 'terminated' || $conn->status === 'pending') {
            throw new PermissionException('Only a running connection can change package.');
        }
        $db = DB::connection('tenant');
        $old = $db->table('packages')->where('id', $conn->package_id)->first() ?? throw new PermissionException('Package missing.');
        $new = $db->table('packages')->where('id', $toPackageId)->where('is_active', true)->first() ?? throw new PermissionException('Unknown or inactive package.');
        if ((int) $old->id === (int) $new->id) {
            throw new PermissionException('The connection already has this package.');
        }
        $min = $this->settings->int('package_change.min_interval_days');
        if ($min > 0 && $db->table('connection_events')->where('connection_id', $conn->id)->where('type', 'package_changed')->where('created_at', '>=', $this->clock->nowUtcPlus("-{$min} days"))->exists()) {
            throw new PermissionException("The package was changed less than {$min} days ago.");
        }
        $upgrade = (int) $new->price_minor > (int) $old->price_minor;
        if ($mode === 'immediate' && $upgrade && $this->settings->bool('package_change.block_when_overdue') && $this->assessor->assess($conn)['overdue_minor'] > 0) {
            throw new PermissionException('Pay the overdue amount before an immediate upgrade.');
        }

        $today = $this->clock->today();
        [$periodStart, $periodEnd, $remaining, $total] = $this->period($conn, $today);
        $adjustment = 0;
        $note = 'The new package starts now.';
        if ($mode === 'next_cycle') {
            $effective = $periodEnd->addDay();
            $note = "The new package and its price start on {$effective->toDateString()}.";
        } else {
            $effective = $today;
            $policy = BillingPolicy::resolve($this->settings, $today);
            $diff = (int) $new->price_minor - (int) $old->price_minor;
            $proration = (string) $this->settings->get('package_change.proration');
            if ($proration !== 'none' && $total > 0 && $remaining > 0) {
                // charge_difference and credit_unused give the same net; only a positive net is billed here
                $net = Pricing::scaled(abs($diff), $remaining, $total, $policy->rounding) * ($diff <=> 0);
                $adjustment = max(0, $net);
                $note = $adjustment > 0 ? 'The difference for the rest of the period is billed now.' : 'No charge for the rest of the period.';
            }
        }

        return ['mode' => $mode, 'from' => (string) $old->name, 'to' => (string) $new->name, 'adjustment_minor' => $adjustment, 'effective_on' => $effective->toDateString(), 'note' => $note];
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: int, 3: int} period start, end, days left including today, days in the period */
    private function period(stdClass $conn, CarbonImmutable $today): array
    {
        if ($conn->billing_type === 'recharge') {
            $end = $conn->expires_on === null ? $today->subDay() : CarbonImmutable::parse((string) $conn->expires_on, 'UTC');
            $remaining = $end < $today ? 0 : Cycle::daysInclusive($today, $end);

            return [$today, $end, $remaining, 30];
        }
        $anchor = (int) ($conn->billing_day ?? 1);
        [$start, $end] = Cycle::periodContaining((string) $conn->billing_cycle, $anchor, $today);

        return [$start, $end, Cycle::daysInclusive($today, $end), Cycle::daysInclusive($start, $end)];
    }

    private function connection(int $actorId, int $connectionId): stdClass
    {
        $this->authorizer->ensure($actorId, 'connections.change_package');
        $conn = DB::connection('tenant')->table('connections')->where('id', $connectionId)->first() ?? throw new PermissionException('Unknown connection.');
        $q = DB::connection('tenant')->table('customers')->where('id', $conn->customer_id);
        if ($this->scoped->apply($q, $actorId, 'connections.change_package')->doesntExist()) {
            throw new PermissionException('Unknown connection.');
        }

        return $conn;
    }
}
