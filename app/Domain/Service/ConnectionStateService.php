<?php

declare(strict_types=1);

namespace App\Domain\Service;

use App\Domain\Billing\BusinessClock;
use App\Domain\Network\NetworkCommands;
use App\Domain\Network\NetworkSync;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\PermissionException;
use App\Domain\Sms\Messaging;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The single door for "what should this line be" (docs/12 §৪). Holds are added and removed here; the level is
 * never set by hand. One call decides, bumps the version, records why, and queues the router commands and the SMS,
 * all in one transaction.
 */
final class ConnectionStateService
{
    public const STAGE = [ServiceStateResolver::FULL => 0, ServiceStateResolver::RESTRICTED => 1, ServiceStateResolver::DISABLED => 2];

    public function __construct(
        private readonly ServiceStateResolver $resolver,
        private readonly NetworkCommands $commands,
        private readonly Messaging $sms,
        private readonly AuditLogger $audit,
        private readonly BusinessClock $clock,
        private readonly PayLinks $links,
    ) {}

    /**
     * Adds a hold, or leaves the existing one as it is. Returns true when a new hold was created.
     *
     * @param  array<string, mixed>  $meta
     */
    public function addHold(int $connectionId, string $reason, string $level, string $source = 'system', ?int $by = null, ?string $note = null, ?string $expiresAt = null, ?string $deferredUntil = null, array $meta = [], string $trigger = 'hold'): bool
    {
        if (! in_array($reason, ServiceStateResolver::REASONS, true) || ! in_array($level, [ServiceStateResolver::RESTRICTED, ServiceStateResolver::DISABLED], true)) {
            throw new PermissionException('Unknown hold.');
        }

        return DB::connection('tenant')->transaction(function () use ($connectionId, $reason, $level, $source, $by, $note, $expiresAt, $deferredUntil, $meta, $trigger): bool {
            $db = DB::connection('tenant');
            $this->lock($connectionId);
            $now = $this->clock->nowUtc();
            $created = $db->table('connection_holds')->insertOrIgnore([
                'connection_id' => $connectionId, 'reason_code' => $reason, 'level' => $level, 'source' => $source, 'set_at' => $now, 'set_by' => $by,
                'stage_since' => $now, 'expires_at' => $expiresAt, 'deferred_until' => $deferredUntil, 'note' => $note === null ? null : mb_substr($note, 0, 255),
                'meta' => $meta === [] ? null : json_encode($meta, JSON_THROW_ON_ERROR),
            ]) > 0;
            if ($created) {
                $this->event($connectionId, 'hold_added', null, $level, $reason, $trigger, $by);
            }
            $this->reevaluate($connectionId, $trigger, $by);

            return $created;
        });
    }

    /** Removes the active hold for a reason. Returns true when there was one. */
    public function clearHold(int $connectionId, string $reason, ?int $by = null, string $trigger = 'hold'): bool
    {
        return DB::connection('tenant')->transaction(function () use ($connectionId, $reason, $by, $trigger): bool {
            $db = DB::connection('tenant');
            $this->lock($connectionId);
            $n = $db->table('connection_holds')->where('connection_id', $connectionId)->where('reason_code', $reason)->whereNull('cleared_at')
                ->update(['cleared_at' => $this->clock->nowUtc(), 'cleared_by' => $by]);
            if ($n > 0) {
                $this->event($connectionId, 'hold_removed', null, null, $reason, $trigger, $by);
            }
            $this->reevaluate($connectionId, $trigger, $by);

            return $n > 0;
        });
    }

    /** Changes the level or the deferral of a hold that is already there. */
    public function updateHold(int $connectionId, string $reason, ?string $level, ?string $deferredUntil, bool $setDeferred, string $trigger, ?int $by = null): void
    {
        DB::connection('tenant')->transaction(function () use ($connectionId, $reason, $level, $deferredUntil, $setDeferred, $trigger, $by): void {
            $set = [];
            if ($level !== null) {
                $set['level'] = $level;
            }
            if ($setDeferred) {
                $set['deferred_until'] = $deferredUntil;
            }
            $this->lock($connectionId);
            if ($set !== []) {
                DB::connection('tenant')->table('connection_holds')->where('connection_id', $connectionId)->where('reason_code', $reason)->whereNull('cleared_at')->update($set);
            }
            $this->reevaluate($connectionId, $trigger, $by);
        });
    }

    /**
     * Decide again. Returns what the line should be and whether that changed anything.
     *
     * @return array{level: string, changed: bool, reasons: list<string>}
     */
    public function reevaluate(int $connectionId, string $trigger, ?int $actorId = null): array
    {
        return DB::connection('tenant')->transaction(function () use ($connectionId, $trigger, $actorId): array {
            $db = DB::connection('tenant');
            $conn = $this->lock($connectionId);
            $now = $this->clock->now();
            $holds = $db->table('connection_holds')->where('connection_id', $connectionId)->whereNull('cleared_at')->get()
                ->map(fn (stdClass $h): array => ServiceStateResolver::holdRow($h))->all();
            $holds = array_values($holds);
            $state = $this->resolver->resolve((string) $conn->status, $holds, $now);
            if ($state->noop) {
                return ['level' => (string) $conn->service_level, 'changed' => false, 'reasons' => $state->reasons];
            }
            $from = (string) $conn->service_level;
            if ($state->level === $from) {
                return ['level' => $from, 'changed' => false, 'reasons' => $state->reasons];
            }

            $version = (int) $conn->state_version + 1;
            $stamp = $this->clock->nowUtc();
            $hasRouter = $conn->router_id !== null && $conn->pppoe_username !== null && in_array($conn->status, ['active', 'paused'], true);
            $db->table('connections')->where('id', $connectionId)->update([
                'service_level' => $state->level, 'state_version' => $version, 'level_changed_at' => $stamp, 'suspend_stage' => self::STAGE[$state->level] ?? 0,
                'stage_since' => $stamp, 'sync_status' => $hasRouter ? 'pending' : 'unknown', 'updated_at' => $stamp,
            ]);
            // anything still waiting for the router was built for the old decision
            $db->table('network_commands')->where('connection_id', $connectionId)->where('status', 'pending')->whereNotNull('state_version')->where('state_version', '<', $version)
                ->update(['status' => 'superseded', 'superseded_at' => $stamp, 'finished_at' => $stamp]);
            $this->event($connectionId, 'level_changed', $from, $state->level, implode(',', $state->reasons), $trigger, $actorId, $version);
            $this->audit->record($actorId, 'connection.level_changed', 'allowed', 'connection', $connectionId, meta: ['from' => $from, 'to' => $state->level, 'reasons' => $state->reasons, 'trigger' => $trigger]);

            if ($hasRouter) {
                $this->queueCommands($conn, $from, $state->level, $version, $trigger);
            }
            $this->notify($conn, $from, $state->level, $version, $state->reasons);

            return ['level' => $state->level, 'changed' => true, 'reasons' => $state->reasons];
        });
    }

    /**
     * Put the router in line with what we want, again. Used by "force sync" and by reconciliation.
     */
    public function resync(int $connectionId, string $trigger, ?int $actorId = null): bool
    {
        return DB::connection('tenant')->transaction(function () use ($connectionId, $trigger, $actorId): bool {
            $db = DB::connection('tenant');
            $conn = $this->lock($connectionId);
            if ($conn->router_id === null || $conn->pppoe_username === null || ! in_array($conn->status, ['active', 'paused'], true)) {
                return false;
            }
            $version = (int) $conn->state_version + 1;
            $stamp = $this->clock->nowUtc();
            $db->table('connections')->where('id', $connectionId)->update(['state_version' => $version, 'sync_status' => 'pending', 'updated_at' => $stamp]);
            $db->table('network_commands')->where('connection_id', $connectionId)->whereIn('status', ['pending', 'failed'])->whereNotNull('state_version')->where('state_version', '<', $version)
                ->update(['status' => 'superseded', 'superseded_at' => $stamp, 'finished_at' => $stamp]);
            $this->event($connectionId, 'force_sync', (string) $conn->service_level, (string) $conn->service_level, null, $trigger, $actorId, $version);
            // from "unknown" so the full path also enables the secret and kicks the session
            $this->queueCommands($conn, 'unknown', (string) $conn->service_level, $version, $trigger);

            return true;
        });
    }

    /** @return array<int, array<string, mixed>> newest first */
    public function timeline(int $connectionId, int $limit = 30): array
    {
        return DB::connection('tenant')->table('connection_events')->where('connection_id', $connectionId)->orderByDesc('id')->limit($limit)
            ->get()->map(fn (stdClass $e): array => (array) $e)->all();
    }

    private function queueCommands(stdClass $conn, string $from, string $to, int $version, string $trigger): void
    {
        $db = DB::connection('tenant');
        $code = (string) $db->table('packages')->where('id', $conn->package_id)->value('code');
        $user = (string) $conn->pppoe_username;
        $key = fn (string $step): string => "svc:{$conn->id}:{$version}:{$step}";
        $priority = $to === ServiceStateResolver::FULL ? 1 : 5; // paid but still cut is the costliest mistake
        $rid = (int) $conn->router_id;
        $q = fn (string $cmd, array $payload, string $step, int $seq) => $this->commands->enqueue($rid, $cmd, $payload, $key($step), (int) $conn->id, 'system', null, $priority, $version, $to, $seq);

        if ($to === ServiceStateResolver::RESTRICTED) {
            $q('enable_secret', ['username' => $user], 'enable', 1);
            $q('set_profile', ['username' => $user, 'profile' => NetworkSync::RESTRICTED_PROFILE], 'profile', 2);
            $q('disconnect_session', ['username' => $user], 'kick', 3);
        } elseif ($to === ServiceStateResolver::DISABLED) {
            $q('disable_secret', ['username' => $user], 'disable', 1);
            $q('disconnect_session', ['username' => $user], 'kick', 2);
        } else {
            $q('enable_secret', ['username' => $user], 'enable', 1);
            $q('set_profile', ['username' => $user, 'profile' => NetworkSync::profileName($code)], 'profile', 2);
            if ($from !== ServiceStateResolver::FULL) {
                $q('disconnect_session', ['username' => $user], 'kick', 3);
            }
        }
    }

    /** @param  list<string>  $reasons */
    private function notify(stdClass $conn, string $from, string $to, int $version, array $reasons): void
    {
        // the "bill overdue" texts are only true when money is why; a staff block or a pause says nothing to the customer
        $billing = array_intersect($reasons, ServiceStateResolver::BILLING_REASONS) !== [];
        $template = match (true) {
            $to === ServiceStateResolver::RESTRICTED && $billing => 'restricted',
            $to === ServiceStateResolver::DISABLED && $billing => 'disabled',
            $from !== ServiceStateResolver::FULL && $to === ServiceStateResolver::FULL => 'reactivated',
            default => null,
        };
        if ($template !== null && $conn->status === 'active') {
            $this->sms->queue((int) $conn->customer_id, $template, ['pay_url' => $this->links->url((string) $conn->uuid)], "svc:{$conn->id}:{$version}", urgent: $to === ServiceStateResolver::FULL);
        }
    }

    private function lock(int $connectionId): stdClass
    {
        return DB::connection('tenant')->table('connections')->where('id', $connectionId)->lockForUpdate()->first() ?? throw new PermissionException('Unknown connection.');
    }

    private function event(int $connectionId, string $type, ?string $from, ?string $to, ?string $reason, ?string $trigger, ?int $actor, ?int $version = null): void
    {
        DB::connection('tenant')->table('connection_events')->insert([
            'connection_id' => $connectionId, 'type' => $type, 'from_level' => $from, 'to_level' => $to, 'reason' => $reason === null ? null : mb_substr($reason, 0, 255),
            'trigger' => $trigger, 'actor_id' => $actor, 'state_version' => $version, 'created_at' => $this->clock->nowUtc(),
        ]);
    }
}
