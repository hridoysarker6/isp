<?php

declare(strict_types=1);

namespace App\Domain\Service;

use App\Domain\Billing\BusinessClock;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use App\Domain\Permissions\ScopedQuery;
use App\Domain\Settings\SettingsResolver;
use Illuminate\Support\Facades\DB;
use stdClass;

/** Read models for the service screens: why a line is limited, what happens next, and the automation overview. */
final class ServiceViews
{
    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly ScopedQuery $scoped,
        private readonly ServiceStateResolver $resolver,
        private readonly DueAssessor $assessor,
        private readonly SuspensionSweep $sweep,
        private readonly IngestionHealth $ingestion,
        private readonly PackageChanges $packages,
        private readonly SettingsResolver $settings,
        private readonly BusinessClock $clock,
    ) {}

    /**
     * Everything the connection page needs to explain itself.
     *
     * @return array<string, mixed>
     */
    public function connection(int $actorId, int $customerId, int $connectionId): array
    {
        $this->authorizer->ensure($actorId, 'customers.view', readOnly: true);
        $db = DB::connection('tenant');
        if ($this->scoped->apply($db->table('customers')->where('id', $customerId), $actorId, 'customers.view')->doesntExist()) {
            throw new PermissionException('Connection not found.');
        }
        $conn = $db->table('connections')->where('id', $connectionId)->where('customer_id', $customerId)->first() ?? throw new PermissionException('Connection not found.');
        $holds = $db->table('connection_holds')->where('connection_id', $connectionId)->whereNull('cleared_at')->orderBy('id')->get();
        $state = $this->resolver->resolve((string) $conn->status, array_values($holds->map(fn (stdClass $h): array => ServiceStateResolver::holdRow($h))->all()), $this->clock->now());
        $a = $this->assessor->assess($conn);
        $escalateAfter = $this->settings->int('suspend.escalate_after_days', $this->assessor->scope($conn));
        $action = (string) $this->settings->get('suspend.action', $this->assessor->scope($conn));

        $next = null;
        if ($a['since'] === null && ($a['upcoming'] ?? null) !== null && ! $holds->contains(fn (stdClass $h): bool => in_array($h->reason_code, ServiceStateResolver::BILLING_REASONS, true))) {
            $next = ['at' => $a['upcoming']->toDateString(), 'what' => $action === 'disable_secret' ? 'disabled' : 'restricted'];
        } else {
            foreach ($holds as $h) {
                if (in_array($h->reason_code, ServiceStateResolver::BILLING_REASONS, true) && $h->deferred_until === null && $h->level === 'restricted' && $action === 'both') {
                    $next = ['at' => $this->clock->dateOf((string) ($h->stage_since ?? $h->set_at))->addDays($escalateAfter)->toDateString(), 'what' => 'disabled'];
                }
                if ($h->deferred_until !== null && $h->deferred_until > $this->clock->nowUtc()) {
                    $next = ['at' => $this->clock->dateOf((string) $h->deferred_until)->subDay()->toDateString(), 'what' => (string) $h->level, 'after_deferral' => true];
                }
            }
        }

        return [
            'level' => (string) $conn->service_level, 'sync_status' => (string) $conn->sync_status, 'actual_level' => $conn->actual_level, 'status' => (string) $conn->status,
            'holds' => $holds->map(fn (stdClass $h): array => [
                'reason' => (string) $h->reason_code, 'level' => (string) $h->level, 'since' => (string) $h->set_at, 'note' => $h->note, 'source' => (string) $h->source,
                'deferred_until' => $h->deferred_until, 'expires_at' => $h->expires_at, 'counts' => in_array($h->reason_code, $state->reasons, true),
            ])->all(),
            'overdue_minor' => $a['overdue_minor'], 'overdue_since' => $a['since']?->toDateString(), 'next' => $next,
            'promise' => $db->table('promises')->where('connection_id', $connectionId)->where('status', 'active')->first(['id', 'promised_until', 'note']),
            'exemption' => $db->table('suspension_exemptions')->where('connection_id', $connectionId)->whereNull('revoked_at')->where('expires_on', '>=', $this->clock->today()->toDateString())->first(['id', 'reason', 'expires_on', 'mode']),
            'timeline' => array_map(fn (array $e): array => ['type' => $e['type'], 'from' => $e['from_level'], 'to' => $e['to_level'], 'reason' => $e['reason'], 'trigger' => $e['trigger'], 'at' => $e['created_at']], array_slice($this->timelineRows($connectionId), 0, 25)),
            'scheduled_change' => $this->packages->scheduledFor($connectionId)[0] ?? null,
            'packages' => $db->table('packages')->where('type', 'pppoe')->where('is_active', true)->orderBy('price_minor')->get(['id', 'name', 'price_minor'])->map(fn (stdClass $p): array => (array) $p)->all(),
            'package_id' => (int) $conn->package_id,
        ];
    }

    /**
     * The automation overview for the owner: what is held, what is coming, what needs a decision.
     *
     * @return array<string, mixed>
     */
    public function overview(int $actorId): array
    {
        $this->authorizer->ensure($actorId, 'service.hold.manual', readOnly: true);
        $db = DB::connection('tenant');
        $gate = $this->ingestion->check();
        $names = fn (array $ids): array => $ids === [] ? [] : $db->table('money_accounts')->whereIn('id', $ids)->pluck('name', 'id')->all();
        $count = fn (string $level): int => (int) $db->table('connections')->where('status', 'active')->where('service_level', $level)->count();

        return [
            'counts' => ['restricted' => $count('restricted'), 'disabled' => $count('disabled'), 'sync_failed' => (int) $db->table('connections')->where('sync_status', 'failed')->count(),
                'sync_pending' => (int) $db->table('connections')->where('sync_status', 'pending')->count()],
            'runs' => $db->table('suspension_runs')->orderByDesc('id')->limit(15)->get()->map(fn (stdClass $r): array => [
                'id' => (int) $r->id, 'kind' => (string) $r->kind, 'status' => (string) $r->status, 'candidates' => (int) $r->candidates, 'executed' => (int) $r->executed,
                'skipped' => (array) json_decode((string) ($r->skipped_by_guard ?? '{}'), true), 'preview' => $r->preview === null ? null : json_decode((string) $r->preview, true), 'started_at' => (string) $r->started_at,
            ])->all(),
            'tomorrow' => array_slice($this->sweep->tomorrow(), 0, 100),
            'terminate_candidates' => array_slice($this->sweep->terminateCandidates(), 0, 100),
            'ingestion' => ['gating' => $names(array_keys($gate['accounts'])) + [], 'gating_why' => $gate['accounts'], 'escalated' => $gate['escalated']],
            'outages' => $db->table('service_outages')->whereNull('ended_at')->orderByDesc('id')->get(['id', 'title', 'pop_id', 'started_at'])->map(fn (stdClass $o): array => (array) $o)->all(),
            'exemptions' => $db->table('suspension_exemptions')->join('connections', 'connections.id', '=', 'suspension_exemptions.connection_id')->join('customers', 'customers.id', '=', 'connections.customer_id')
                ->whereNull('suspension_exemptions.revoked_at')->where('suspension_exemptions.expires_on', '>=', $this->clock->today()->toDateString())->orderBy('suspension_exemptions.expires_on')->limit(100)
                ->get(['suspension_exemptions.id', 'customers.name', 'customers.code', 'suspension_exemptions.reason', 'suspension_exemptions.expires_on', 'suspension_exemptions.mode'])->map(fn (stdClass $e): array => (array) $e)->all(),
            'promises' => $db->table('promises')->join('customers', 'customers.id', '=', 'promises.customer_id')->where('promises.status', 'active')->orderBy('promises.promised_until')->limit(100)
                ->get(['promises.id', 'customers.name', 'customers.code', 'promises.promised_until', 'promises.note'])->map(fn (stdClass $e): array => (array) $e)->all(),
            'sync_failed' => $db->table('connections')->join('customers', 'customers.id', '=', 'connections.customer_id')->where('connections.sync_status', 'failed')->limit(50)
                ->get(['connections.id', 'connections.customer_id', 'customers.name', 'connections.pppoe_username', 'connections.service_level'])->map(fn (stdClass $e): array => (array) $e)->all(),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function timelineRows(int $connectionId): array
    {
        return array_values(DB::connection('tenant')->table('connection_events')->where('connection_id', $connectionId)->orderByDesc('id')->limit(25)->get()->map(fn (stdClass $e): array => (array) $e)->all());
    }
}
