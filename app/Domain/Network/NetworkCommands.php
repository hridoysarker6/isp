<?php

declare(strict_types=1);

namespace App\Domain\Network;

use App\Domain\Encryption\TenantCipher;
use App\Domain\Events\CorrelationContext;
use App\Domain\OperatingMode\SideEffectGuard;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;
use stdClass;

/**
 * The outbox for everything that must reach a router. Services only queue; `runDue` delivers.
 *
 * Safety rules (docs/03, docs/12):
 *  - a router we do not own (write_owner = legacy) or one in shadow mode never receives a command;
 *    the command is marked skipped_shadow and logged for the pilot comparison;
 *  - an unreachable router trips a per-router circuit breaker, and the rest of its queue waits;
 *  - fail-open: when a router is down we never "give up" by cutting service, and cut-off commands
 *    (disable/remove) are not sent while the breaker is open; they wait until the router is back.
 */
final class NetworkCommands
{
    public const BREAKER_THRESHOLD = 3;

    public const BREAKER_SECONDS = 300;

    public const MAX_ATTEMPTS = 6;

    /** Commands that take service away from a customer; these wait out a breaker instead of being retried blindly. */
    public const CUT_OFF = ['disable_secret', 'remove_secret', 'disconnect_session', 'remove_hotspot_user'];

    public function __construct(
        private readonly NetworkDriver $driver,
        private readonly Routers $routers,
        private readonly SideEffectGuard $guard,
        private readonly CorrelationContext $correlation,
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
        private readonly TenantCipher $cipher,
    ) {}

    /**
     * Idempotent: the same command_key is queued once. Returns the command id.
     *
     * @param  array<string, mixed>  $payload
     */
    public function enqueue(int $routerId, string $command, array $payload, string $commandKey, ?int $connectionId = null, string $by = 'system', ?int $userId = null, int $priority = 5, ?int $stateVersion = null, ?string $targetLevel = null, int $sequenceNo = 0): int
    {
        $db = DB::connection('tenant');
        $existing = $db->table('network_commands')->where('command_key', $commandKey)->value('id');
        if ($existing !== null) {
            return (int) $existing;
        }
        $now = $this->now();

        return (int) $db->table('network_commands')->insertGetId([
            'router_id' => $routerId, 'connection_id' => $connectionId, 'command' => $command, 'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'command_key' => $commandKey, 'status' => 'pending', 'next_attempt_at' => $now, 'requested_by' => $by, 'requested_by_user' => $userId,
            'correlation_id' => $this->correlation->id(), 'priority' => $priority, 'created_at' => $now,
            'state_version' => $stateVersion, 'target_level' => $targetLevel, 'sequence_no' => $sequenceNo,
        ]);
    }

    /**
     * Deliver commands that are due. Per router, strictly in creation order.
     *
     * @return array{done: int, skipped: int, failed: int, waiting: int}
     */
    public function runDue(int $limit = 100): array
    {
        $db = DB::connection('tenant');
        $out = ['done' => 0, 'skipped' => 0, 'failed' => 0, 'waiting' => 0];
        $now = $this->now();
        $due = $db->table('network_commands')->where('status', 'pending')->where('next_attempt_at', '<=', $now)
            ->orderBy('priority')->orderBy('id')->limit($limit)->get();
        $blocked = []; // routers that failed in this pass: later commands for them wait

        foreach ($due as $cmd) {
            $rid = (int) $cmd->router_id;
            if (isset($blocked[$rid])) {
                $out['waiting']++;

                continue;
            }
            if ($this->isStale($cmd)) {
                $this->supersede((int) $cmd->id);
                $out['skipped']++;

                continue;
            }
            $router = $db->table('routers')->where('id', $rid)->first();
            if ($router === null) {
                $this->finish((int) $cmd->id, 'dead', 'router no longer exists');
                $out['failed']++;

                continue;
            }
            if ($router->mode === 'shadow' || $router->write_owner !== 'new') {
                $this->shadow($cmd, $router);
                $out['skipped']++;

                continue;
            }
            if ($router->breaker_open_until !== null && $router->breaker_open_until > $now) {
                $out['waiting']++; // breaker open: leave it, no attempt is consumed
                $blocked[$rid] = true;

                continue;
            }
            if ($this->tunnelDown($router)) {
                $out['waiting']++; // fail-open: the VPN to this router is down, nothing is sent and nothing is cut
                $blocked[$rid] = true;

                continue;
            }
            $result = $this->attempt($cmd, $router);
            $out[$result]++;
            if ($result === 'waiting') {
                $blocked[$rid] = true;
            }
        }

        return $out;
    }

    /** A user cancels a command that has not run yet. */
    public function cancel(int $actorId, int $commandId): void
    {
        $this->authorizer->ensure($actorId, 'commands.cancel');
        $n = DB::connection('tenant')->table('network_commands')->where('id', $commandId)->whereIn('status', ['pending', 'failed'])
            ->update(['status' => 'superseded', 'superseded_at' => $this->now(), 'finished_at' => $this->now()]);
        if ($n === 0) {
            throw new PermissionException('Only a waiting command can be cancelled.');
        }
        $this->audit->record($actorId, 'network_command.cancelled', 'allowed', 'network_command', $commandId);
    }

    /** @return array<int, array<string, mixed>> */
    public function recent(int $actorId, int $limit = 50): array
    {
        $this->authorizer->ensure($actorId, 'routers.view', readOnly: true);

        return DB::connection('tenant')->table('network_commands')->join('routers', 'routers.id', '=', 'network_commands.router_id')
            ->orderByDesc('network_commands.id')->limit($limit)
            ->get(['network_commands.id', 'network_commands.command', 'network_commands.status', 'network_commands.attempts', 'network_commands.last_error', 'network_commands.created_at', 'routers.name as router'])
            ->map(fn (stdClass $r): array => (array) $r)->all();
    }

    private function shadow(stdClass $cmd, stdClass $router): void
    {
        $reason = $router->mode === 'shadow' ? 'router is in shadow mode' : 'router is still written by the legacy system';
        $this->guard->run('router', (string) $cmd->command, ['router' => $router->name, 'command' => $cmd->command, 'payload' => $this->redact((string) $cmd->payload), 'reason' => $reason], fn () => null);
        DB::connection('tenant')->table('network_command_attempts')->insert(['command_id' => $cmd->id, 'started_at' => $this->now(), 'finished_at' => $this->now(), 'outcome' => 'skipped', 'error' => $reason]);
        $this->finish((int) $cmd->id, 'skipped_shadow', null);
    }

    /** @return 'done'|'failed'|'waiting' */
    private function attempt(stdClass $cmd, stdClass $router): string
    {
        $db = DB::connection('tenant');
        $started = $this->now();
        $attempts = (int) $cmd->attempts + 1;
        $db->table('network_commands')->where('id', $cmd->id)->update(['status' => 'running', 'attempts' => $attempts]);
        $attemptId = (int) $db->table('network_command_attempts')->insertGetId(['command_id' => $cmd->id, 'started_at' => $started, 'outcome' => 'failed']);

        try {
            $payload = json_decode((string) $cmd->payload, true, 512, JSON_THROW_ON_ERROR);
            $payload = is_array($payload) ? $payload : [];
            if (isset($payload['password_encrypted'])) {
                $payload['password'] = $this->cipher->decrypt((string) $payload['password_encrypted']);
                unset($payload['password_encrypted']);
            }
            $resp = $this->driver->execute($this->routers->target($router), (string) $cmd->command, $payload);
        } catch (CommandRejected $e) {
            $db->table('network_command_attempts')->where('id', $attemptId)->update(['finished_at' => $this->now(), 'outcome' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)]);
            $this->finish((int) $cmd->id, 'dead', $e->getMessage()); // the router said no: a retry cannot help

            return 'failed';
        } catch (RouterUnreachable $e) {
            $db->table('network_command_attempts')->where('id', $attemptId)->update(['finished_at' => $this->now(), 'outcome' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)]);
            $this->tripBreaker($router);
            if ($attempts >= self::MAX_ATTEMPTS && ! in_array($cmd->command, self::CUT_OFF, true)) {
                $this->finish((int) $cmd->id, 'dead', $e->getMessage());

                return 'failed';
            }
            // fail-open: a cut-off command keeps waiting however long the router is down; it never gives up into "dead"
            $delay = min(3600, 30 * (2 ** ($attempts - 1)));
            $db->table('network_commands')->where('id', $cmd->id)->update([
                'status' => 'pending', 'last_error' => mb_substr($e->getMessage(), 0, 500),
                'next_attempt_at' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->modify("+{$delay} seconds")->format('Y-m-d H:i:s'),
            ]);

            return 'waiting';
        }

        $db->table('network_command_attempts')->where('id', $attemptId)->update(['finished_at' => $this->now(), 'outcome' => 'ok', 'router_response' => mb_substr($resp, 0, 500)]);
        $db->table('routers')->where('id', $router->id)->update(['failure_streak' => 0, 'breaker_open_until' => null, 'status' => 'up', 'last_seen_at' => $this->now()]);
        $this->finish((int) $cmd->id, 'succeeded', null);

        return 'done';
    }

    private function tunnelDown(stdClass $router): bool
    {
        if ($router->tunnel_uuid === null) {
            return false;
        }

        return DB::connection('central')->table('router_tunnels')->where('router_uuid', $router->tunnel_uuid)->value('status') === 'down';
    }

    private function tripBreaker(stdClass $router): void
    {
        $streak = (int) $router->failure_streak + 1;
        $set = ['failure_streak' => $streak, 'status' => 'down'];
        if ($streak >= self::BREAKER_THRESHOLD) {
            $set['breaker_open_until'] = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->modify('+'.self::BREAKER_SECONDS.' seconds')->format('Y-m-d H:i:s');
        }
        DB::connection('tenant')->table('routers')->where('id', $router->id)->update($set);
    }

    /** A command built for an older decision about the line must never run (docs/12 §৫.২). */
    private function isStale(stdClass $cmd): bool
    {
        if ($cmd->connection_id === null || $cmd->state_version === null) {
            return false;
        }
        $current = DB::connection('tenant')->table('connections')->where('id', $cmd->connection_id)->value('state_version');

        return $current !== null && (int) $cmd->state_version < (int) $current;
    }

    private function supersede(int $id): void
    {
        $db = DB::connection('tenant');
        $cmd = $db->table('network_commands')->where('id', $id)->first();
        $db->table('network_commands')->where('id', $id)->update(['status' => 'superseded', 'superseded_at' => $this->now(), 'finished_at' => $this->now()]);
        if ($cmd !== null && $cmd->connection_id !== null) {
            $db->table('connection_events')->insert(['connection_id' => $cmd->connection_id, 'type' => 'command_superseded', 'reason' => (string) $cmd->command, 'state_version' => $cmd->state_version, 'created_at' => $this->now()]);
        }
    }

    private function finish(int $id, string $status, ?string $error): void
    {
        $db = DB::connection('tenant');
        $db->table('network_commands')->where('id', $id)->update([
            'status' => $status, 'finished_at' => $this->now(), 'last_error' => $error === null ? null : mb_substr($error, 0, 500),
        ]);
        $this->settleConnection($id, $status);
    }

    /** When the last command of the current decision ends, the line's sync state is known. */
    private function settleConnection(int $id, string $status): void
    {
        $db = DB::connection('tenant');
        $cmd = $db->table('network_commands')->where('id', $id)->first();
        if ($cmd === null || $cmd->connection_id === null || $cmd->state_version === null) {
            return;
        }
        $conn = $db->table('connections')->where('id', $cmd->connection_id)->first();
        if ($conn === null || (int) $conn->state_version !== (int) $cmd->state_version) {
            return;
        }
        if ($status === 'dead') {
            $db->table('connections')->where('id', $conn->id)->update(['sync_status' => 'failed']);
            $db->table('connection_events')->insert(['connection_id' => $conn->id, 'type' => ($cmd->target_level === 'full' ? 'reactivation_failed' : 'sync_failed'), 'to_level' => $cmd->target_level, 'reason' => (string) $cmd->last_error, 'state_version' => $cmd->state_version, 'created_at' => $this->now()]);

            return;
        }
        $open = $db->table('network_commands')->where('connection_id', $conn->id)->where('state_version', $cmd->state_version)->whereIn('status', ['pending', 'running', 'failed'])->exists();
        if ($open) {
            return;
        }
        if ($db->table('network_commands')->where('connection_id', $conn->id)->where('state_version', $cmd->state_version)->where('status', 'dead')->exists()) {
            return;
        }
        if ($status === 'succeeded') {
            $db->table('connections')->where('id', $conn->id)->update(['sync_status' => 'in_sync', 'actual_level' => $cmd->target_level, 'actual_level_at' => $this->now()]);
        } elseif ($status === 'skipped_shadow') {
            $db->table('connections')->where('id', $conn->id)->update(['sync_status' => 'unknown']); // nothing reached the router, so we cannot say it matches
        }
    }

    /** Passwords never go into the shadow log. */
    private function redact(string $json): mixed
    {
        $data = json_decode($json, true);
        if (is_array($data)) {
            foreach (['password', 'password_encrypted'] as $k) {
                if (isset($data[$k])) {
                    $data[$k] = '***';
                }
            }
        }

        return $data;
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
