<?php

declare(strict_types=1);

namespace App\Domain\Service;

use App\Domain\Billing\BusinessClock;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use App\Domain\Settings\SettingsResolver;
use App\Domain\Sms\Messaging;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The daily "who is behind" job (docs/10 §৯ EvaluateDue / EvaluateExpiry) with every safety guard of docs/12 §৬.
 * It decides who to limit; ConnectionStateService does the limiting. Runs once per kind per day (the run key).
 */
final class SuspensionSweep
{
    /** A very small ISP never trips the percentage guard just because 10% of 12 customers is one. */
    public const MIN_BATCH = 5;

    /** A dry run looks but leaves no trace. */
    private bool $record = true;

    public function __construct(
        private readonly ConnectionStateService $state,
        private readonly DueAssessor $assessor,
        private readonly Reactivation $reactivation,
        private readonly IngestionHealth $ingestion,
        private readonly SettingsResolver $settings,
        private readonly Messaging $sms,
        private readonly BusinessClock $clock,
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly PayLinks $links,
    ) {}

    /**
     * @return array{status: string, candidates: int, executed: int, skipped: array<string, int>, run_id: ?int}
     */
    public function run(string $kind, bool $dryRun = false, bool $approved = false, ?int $approverId = null): array
    {
        $this->record = ! $dryRun;
        $today = $this->clock->today();
        $db = DB::connection('tenant');
        $key = "{$kind}:{$today->toDateString()}";
        $empty = fn (string $status): array => ['status' => $status, 'candidates' => 0, 'executed' => 0, 'skipped' => [], 'run_id' => null];

        if (! $this->settings->bool('suspend.enabled')) {
            return $empty('disabled');
        }
        if (in_array((string) $today->dayOfWeekIso, array_filter(explode(',', $this->settings->string('suspend.weekdays_off'))), true)) {
            $this->maintainAll($kind); // a day off still lifts holds for people who paid; it just adds none

            return $empty('day_off');
        }
        $existing = $db->table('suspension_runs')->where('run_key', $key)->first();
        if ($existing !== null && ! ($approved && $existing->status === 'held_for_approval') && ! $dryRun) {
            return ['status' => (string) $existing->status, 'candidates' => (int) $existing->candidates, 'executed' => (int) $existing->executed,
                'skipped' => (array) json_decode((string) ($existing->skipped_by_guard ?? '{}'), true), 'run_id' => (int) $existing->id];
        }

        $this->warnTomorrow($kind, $today, $dryRun);
        [$candidates, $skipped, $details] = $this->candidates($kind, $today);
        $total = count($candidates);
        $limit = $this->limit($kind);
        $held = ! $approved && ($total > $limit['threshold'] || $total > $limit['max_per_run']);
        $status = $held ? 'held_for_approval' : ($approved ? 'approved' : 'completed');

        if ($dryRun) {
            return ['status' => $held ? 'would_hold' : 'would_run', 'candidates' => $total, 'executed' => 0, 'skipped' => array_map('count', $skipped), 'run_id' => null];
        }

        $executed = 0;
        if (! $held) {
            $mode = $this->settings->get('suspend.mode');
            foreach ($candidates as $conn) {
                if ($mode === 'notify_only') {
                    continue;
                }
                $executed += $this->limit1($conn, $today) ? 1 : 0;
            }
        }
        $summary = array_map('count', $skipped);
        $preview = $held ? $this->previewOf($details, $limit, $kind) : null;
        $row = [
            'kind' => $kind, 'status' => $status, 'candidates' => $total, 'executed' => $executed,
            'skipped_by_guard' => json_encode($summary, JSON_THROW_ON_ERROR), 'preview' => $preview === null ? null : json_encode($preview, JSON_THROW_ON_ERROR),
            'approved_by' => $approved ? $approverId : null, 'finished_at' => $this->clock->nowUtc(),
        ];
        if ($existing === null) {
            $runId = (int) $db->table('suspension_runs')->insertGetId(['run_key' => $key, 'started_at' => $this->clock->nowUtc()] + $row);
        } else {
            $runId = (int) $existing->id;
            $db->table('suspension_runs')->where('id', $runId)->update($row);
        }
        if ($held) {
            $this->audit->record(null, 'suspension.run_held', 'allowed', 'suspension_run', $runId, meta: ['kind' => $kind, 'candidates' => $total, 'threshold' => $limit['threshold']]);
        }
        $this->maintainAll($kind); // lift, defer and escalate what already exists

        return ['status' => $status, 'candidates' => $total, 'executed' => $executed, 'skipped' => $summary, 'run_id' => $runId];
    }

    /**
     * A person looks at the held list and lets it go ahead.
     *
     * @return array{status: string, candidates: int, executed: int, skipped: array<string, int>, run_id: ?int}
     */
    public function approve(int $actorId, int $runId): array
    {
        $this->authorizer->ensure($actorId, 'suspension.run.approve');
        $run = DB::connection('tenant')->table('suspension_runs')->where('id', $runId)->first() ?? throw new PermissionException('Unknown run.');
        if ($run->status !== 'held_for_approval') {
            throw new PermissionException('Only a held run can be approved.');
        }
        $this->audit->record($actorId, 'suspension.run_approved', 'allowed', 'suspension_run', $runId, meta: ['candidates' => $run->candidates]);

        return $this->run((string) $run->kind, approved: true, approverId: $actorId);
    }

    public function cancel(int $actorId, int $runId): void
    {
        $this->authorizer->ensure($actorId, 'suspension.run.approve');
        $n = DB::connection('tenant')->table('suspension_runs')->where('id', $runId)->where('status', 'held_for_approval')->update(['status' => 'canceled', 'finished_at' => $this->clock->nowUtc()]);
        if ($n === 0) {
            throw new PermissionException('Only a held run can be cancelled.');
        }
        $this->audit->record($actorId, 'suspension.run_cancelled', 'allowed', 'suspension_run', $runId);
    }

    /**
     * Who would be limited tomorrow: the list staff can chase today (docs/12 §৬.২).
     *
     * @return list<array{connection_id: int, customer: string, code: string, amount_minor: int, since: string}>
     */
    public function tomorrow(): array
    {
        $today = $this->clock->today();
        $out = [];
        foreach ($this->activeConnections() as $conn) {
            $a = $this->assessor->assess($conn, $today->addDay());
            if ($a['since'] !== null && $a['since'] <= $today->addDay() && ! $this->hasHold((int) $conn->id)) {
                $c = DB::connection('tenant')->table('customers')->where('id', $conn->customer_id)->first(['name', 'code']);
                $out[] = ['connection_id' => (int) $conn->id, 'customer' => (string) ($c->name ?? ''), 'code' => (string) ($c->code ?? ''), 'amount_minor' => $a['overdue_minor'], 'since' => $a['since']->toDateString()];
            }
        }

        return $out;
    }

    /**
     * Disabled for a long time: the people a human should decide about (docs/12 §৩.১ ধাপ ৩). Never terminated automatically.
     *
     * @return list<array{connection_id: int, customer: string, disabled_days: int}>
     */
    public function terminateCandidates(): array
    {
        $db = DB::connection('tenant');
        $cut = $this->clock->nowUtcPlus('-'.$this->settings->int('suspend.terminate_notice_days').' days');
        $rows = $db->table('connection_holds')->join('connections', 'connections.id', '=', 'connection_holds.connection_id')->join('customers', 'customers.id', '=', 'connections.customer_id')
            ->whereNull('connection_holds.cleared_at')->whereIn('connection_holds.reason_code', ServiceStateResolver::BILLING_REASONS)->where('connection_holds.level', 'disabled')
            ->where('connections.status', 'active')->where('connection_holds.set_at', '<=', $cut)
            ->get(['connections.id as cid', 'customers.name', 'connection_holds.set_at']);

        return array_values($rows->map(fn (stdClass $r): array => ['connection_id' => (int) $r->cid, 'customer' => (string) $r->name, 'disabled_days' => (int) $this->clock->dateOf((string) $r->set_at)->diffInDays($this->clock->today())])->all());
    }

    /** @return array{0: list<stdClass>, 1: array<string, list<int>>, 2: array<int, array<string, mixed>>} */
    private function candidates(string $kind, CarbonImmutable $today): array
    {
        $db = DB::connection('tenant');
        $skipped = [];
        $ok = [];
        $details = [];
        $gate = $this->ingestion->check();
        $exposed = $this->ingestion->exposedCustomers(array_keys($gate['accounts']));
        $wholeNetworkDown = false;
        $outagePops = [];
        foreach ($db->table('service_outages')->whereNull('ended_at')->get(['pop_id']) as $o) {
            if ($o->pop_id === null) {
                $wholeNetworkDown = true;
            } else {
                $outagePops[(int) $o->pop_id] = true;
            }
        }
        $outageOn = $this->settings->bool('suspend.pause_during_outage');
        $skip = function (string $why, stdClass $conn) use (&$skipped): void {
            $skipped[$why][] = (int) $conn->id;
        };

        foreach ($this->activeConnections($kind) as $conn) {
            $a = $this->assessor->assess($conn, $today);
            if ($a['since'] === null || $a['since'] > $today || $this->hasHold((int) $conn->id)) {
                continue;
            }
            $scope = $this->assessor->scope($conn);
            if (! $this->settings->bool('suspend.enabled', $scope)) {
                $skip('disabled_for_scope', $conn);

                continue;
            }
            $exempt = $db->table('suspension_exemptions')->where('connection_id', $conn->id)->whereNull('revoked_at')->where('expires_on', '>=', $today->toDateString())->first();
            if ($exempt !== null) {
                $skip($exempt->mode === 'notify_only' ? 'notify_only' : 'exempt', $conn);

                continue;
            }
            if ($db->table('promises')->where('connection_id', $conn->id)->where('status', 'active')->where('promised_until', '>=', $today->toDateString())->exists()) {
                $skip('promise', $conn);

                continue;
            }
            if ($a['overdue_minor'] < $this->settings->int('suspend.min_due_minor', $scope) && $kind === 'due') {
                $skip('below_min_due', $conn);

                continue;
            }
            if ($outageOn && ($wholeNetworkDown || ($conn->pop_id !== null && isset($outagePops[(int) $conn->pop_id])))) {
                $skip('outage', $conn);

                continue;
            }
            if (isset($exposed[(int) $conn->customer_id])) {
                $skip('ingestion_unhealthy', $conn);

                continue;
            }
            if ($this->settings->bool('suspend.skip_if_unmatched_candidate') && $this->unmatchedSkip($conn)) {
                $skip('unmatched_payment', $conn);

                continue;
            }
            if ($this->settings->bool('suspend.require_warning_sent') && ! $this->warned($conn, $a['since']) && $this->skippedForWarning($conn) < 2) {
                $this->note($conn, 'skipped_no_warning');
                $skip('no_warning', $conn);

                continue;
            }
            $ok[] = $conn;
            $details[(int) $conn->id] = ['amount_minor' => $a['overdue_minor'], 'since' => $a['since']->toDateString()];
        }

        return [$ok, $skipped, $details];
    }

    /** Puts the first hold on one connection. */
    private function limit1(stdClass $conn, CarbonImmutable $today): bool
    {
        $a = $this->assessor->assess($conn, $today);
        $scope = $this->assessor->scope($conn);
        $level = ServiceStateResolver::ladderLevel((string) $this->settings->get('suspend.action', $scope), 0, $this->settings->int('suspend.escalate_after_days', $scope));

        return $this->state->addHold((int) $conn->id, $a['reason'], $level, 'system', null, null, null, null, ['overdue_at_set' => $a['overdue_minor']], 'nightly');
    }

    /** @return array{threshold: int, max_per_run: int, expected: ?int, mode: string} */
    private function limit(string $kind): array
    {
        $db = DB::connection('tenant');
        $history = $db->table('suspension_runs')->where('kind', $kind)->whereIn('status', ['completed', 'approved'])->orderByDesc('id')->limit(3)->pluck('executed');
        $active = max(1, (int) $db->table('connections')->where('status', 'active')->count());
        if ($history->count() >= 3) {
            $expected = intdiv((int) $history->sum(), 3);
            $tolerance = $this->settings->int('suspend.blast_radius.tolerance_percent');
            $threshold = intdiv($expected * (100 + $tolerance), 100);
            $mode = 'baseline';
        } else {
            $expected = null;
            $threshold = intdiv($active * $this->settings->int('suspend.max_batch_percent'), 100);
            $mode = 'fixed_percent';
        }

        return ['threshold' => max($threshold, self::MIN_BATCH), 'max_per_run' => $this->settings->int('suspend.max_per_run'), 'expected' => $expected, 'mode' => $mode];
    }

    /**
     * @param  array<int, array<string, mixed>>  $details
     * @param  array{threshold: int, max_per_run: int, expected: ?int, mode: string}  $limit
     * @return array<string, mixed>
     */
    private function previewOf(array $details, array $limit, string $kind): array
    {
        $names = DB::connection('tenant')->table('connections')->join('customers', 'customers.id', '=', 'connections.customer_id')->whereIn('connections.id', array_keys($details))->pluck('customers.name', 'connections.id');
        $list = [];
        foreach ($details as $id => $d) {
            $list[] = ['connection_id' => $id, 'customer' => (string) ($names[$id] ?? ''), 'amount_minor' => $d['amount_minor'], 'since' => $d['since']];
        }

        return ['kind' => $kind, 'count' => count($details), 'threshold' => $limit['threshold'], 'expected' => $limit['expected'], 'basis' => $limit['mode'], 'list' => array_slice($list, 0, 200)];
    }

    private function warnTomorrow(string $kind, CarbonImmutable $today, bool $dryRun): void
    {
        if ($dryRun) {
            return;
        }
        foreach ($this->activeConnections($kind) as $conn) {
            $a = $this->assessor->assess($conn, $today);
            $upcoming = $a['upcoming'] ?? null;
            if ($upcoming === null || ! $upcoming->equalTo($today->addDay()) || $this->hasHold((int) $conn->id)) {
                continue;
            }
            $amount = $conn->billing_type === 'recharge' ? '' : $this->taka($this->owedTotal((int) $conn->id));
            $this->sms->queue((int) $conn->customer_id, 'pre_restrict_warning', ['amount' => $amount, 'pay_url' => $this->links->url((string) $conn->uuid)], "warn:{$conn->id}:{$upcoming->toDateString()}", urgent: true);
        }
    }

    private function warned(stdClass $conn, CarbonImmutable $since): bool
    {
        $m = DB::connection('tenant')->table('sms_messages')->where('dedupe_key', "warn:{$conn->id}:{$since->toDateString()}")->first(['status']);

        return $m !== null && in_array($m->status, ['sent', 'delivered', 'skipped_shadow'], true);
    }

    private function skippedForWarning(stdClass $conn): int
    {
        return (int) DB::connection('tenant')->table('connection_events')->where('connection_id', $conn->id)->where('type', 'skipped_no_warning')->count();
    }

    private function unmatchedSkip(stdClass $conn): bool
    {
        $db = DB::connection('tenant');
        $has = $db->table('incoming_payments')->where('status', 'unmatched')->where('matched_customer_id', $conn->customer_id)->where('match_confidence', '>=', 60)->exists();
        if (! $has) {
            return false;
        }
        if ((int) $db->table('connection_events')->where('connection_id', $conn->id)->where('type', 'skipped_unmatched')->count() >= $this->settings->int('suspend.unmatched_skip.max_runs')) {
            return false;
        }
        $this->note($conn, 'skipped_unmatched');

        return true;
    }

    private function note(stdClass $conn, string $type): void
    {
        if (! $this->record) {
            return;
        }
        DB::connection('tenant')->table('connection_events')->insert(['connection_id' => $conn->id, 'type' => $type, 'trigger' => 'nightly', 'created_at' => $this->clock->nowUtc()]);
    }

    private function maintainAll(string $kind): void
    {
        $reason = $kind === 'expiry' ? 'validity_expired' : 'billing_overdue';
        foreach (DB::connection('tenant')->table('connection_holds')->whereNull('cleared_at')->where('reason_code', $reason)->pluck('connection_id')->unique() as $id) {
            $this->reactivation->maintain((int) $id, 'nightly');
        }
    }

    private function hasHold(int $connectionId): bool
    {
        return DB::connection('tenant')->table('connection_holds')->where('connection_id', $connectionId)->whereNull('cleared_at')->whereIn('reason_code', ServiceStateResolver::BILLING_REASONS)->exists();
    }

    /** @return iterable<stdClass> */
    private function activeConnections(?string $kind = null): iterable
    {
        $q = DB::connection('tenant')->table('connections')->where('status', 'active');
        if ($kind === 'due') {
            $q->where('billing_type', '!=', 'recharge');
        } elseif ($kind === 'expiry') {
            $q->where('billing_type', 'recharge');
        }

        return $q->orderBy('id')->cursor();
    }

    private function owedTotal(int $connectionId): int
    {
        return (int) DB::connection('tenant')->table('invoices')->where('connection_id', $connectionId)->whereIn('status', ['issued', 'partial'])
            ->selectRaw('COALESCE(SUM(total_minor - paid_minor - credited_minor - written_off_minor), 0) as n')->value('n');
    }

    private function taka(int $minor): string
    {
        $whole = intdiv($minor, 100);
        $frac = $minor % 100;

        return $frac === 0 ? (string) $whole : $whole.'.'.str_pad((string) $frac, 2, '0', STR_PAD_LEFT);
    }
}
