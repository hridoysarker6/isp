<?php

declare(strict_types=1);

namespace App\Domain\Network;

use App\Domain\Permissions\Authorizer;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

/**
 * Reads who is online (read-only, so it also works in shadow mode) and keeps three things:
 * the live picture (online_sessions), the compliance record (session_history, never deleted by
 * a tenant) and a daily roll-up (usage_daily). A router we cannot reach changes nothing.
 */
final class SessionMonitor
{
    public function __construct(
        private readonly NetworkDriver $driver,
        private readonly Routers $routers,
        private readonly Authorizer $authorizer,
        private readonly ClockInterface $clock,
    ) {}

    /** @return array{started: int, ended: int, online: int}|array{error: string} */
    public function poll(int $routerId): array
    {
        $db = DB::connection('tenant');
        $router = $db->table('routers')->where('id', $routerId)->first();
        if ($router === null || $router->api_user_encrypted === null) {
            return ['error' => 'router not ready'];
        }
        $now = $this->now();
        if ($router->breaker_open_until !== null && $router->breaker_open_until > $now) {
            return ['error' => 'breaker open'];
        }
        try {
            $sessions = $this->driver->activeSessions($this->routers->target($router));
        } catch (RouterUnreachable $e) {
            $db->table('routers')->where('id', $routerId)->update(['status' => 'down']);

            return ['error' => $e->getMessage()]; // sessions stay as they were: we do not guess that people went offline
        }

        $byUser = $db->table('connections')->whereNotNull('pppoe_username')->pluck('id', 'pppoe_username');
        $known = $db->table('online_sessions')->where('router_id', $routerId)->get()->keyBy('session_id');
        $seen = [];
        $started = 0;

        foreach ($sessions as $s) {
            $seen[$s['session_id']] = true;
            $connId = $byUser[$s['username']] ?? null;
            $startedAt = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->modify("-{$s['uptime_sec']} seconds")->format('Y-m-d H:i:s');
            if ($known->has($s['session_id'])) {
                $db->table('online_sessions')->where('router_id', $routerId)->where('session_id', $s['session_id'])->update(['uptime_sec' => $s['uptime_sec'], 'ip' => $s['ip'], 'last_seen_at' => $now]);

                continue;
            }
            $db->table('online_sessions')->insert([
                'connection_id' => $connId, 'router_id' => $routerId, 'session_id' => $s['session_id'], 'username' => $s['username'], 'ip' => $s['ip'],
                'caller_mac' => $s['mac'], 'uptime_sec' => $s['uptime_sec'], 'started_at' => $startedAt, 'last_seen_at' => $now,
            ]);
            $db->table('session_history')->insert([
                'connection_id' => $connId, 'router_id' => $routerId, 'session_id' => $s['session_id'], 'username' => $s['username'],
                'ip' => $s['ip'], 'mac' => $s['mac'], 'started_at' => $startedAt,
            ]);
            if ($connId !== null) {
                $this->bump((int) $connId, 1, 0);
            }
            $started++;
        }

        $ended = 0;
        foreach ($known as $sid => $row) {
            if (isset($seen[$sid])) {
                continue;
            }
            $db->table('session_history')->where('router_id', $routerId)->where('session_id', $sid)->whereNull('ended_at')
                ->update(['ended_at' => $now, 'terminate_cause' => 'not-seen']);
            $db->table('online_sessions')->where('id', $row->id)->delete();
            if ($row->connection_id !== null) {
                $this->bump((int) $row->connection_id, 0, (int) $row->uptime_sec);
            }
            $ended++;
        }
        $db->table('routers')->where('id', $routerId)->update(['status' => 'up', 'last_seen_at' => $now, 'failure_streak' => 0]);

        return ['started' => $started, 'ended' => $ended, 'online' => count($sessions)];
    }

    /** @return array<int, array{started: int, ended: int, online: int}|array{error: string}> */
    public function pollAll(): array
    {
        $out = [];
        foreach (DB::connection('tenant')->table('routers')->pluck('id') as $id) {
            $out[(int) $id] = $this->poll((int) $id);
        }

        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    public function online(int $actorId, ?int $routerId = null, int $limit = 200): array
    {
        $this->authorizer->ensure($actorId, 'routers.view', readOnly: true);
        $q = DB::connection('tenant')->table('online_sessions')->leftJoin('connections', 'connections.id', '=', 'online_sessions.connection_id')
            ->leftJoin('customers', 'customers.id', '=', 'connections.customer_id')->orderBy('online_sessions.username')->limit($limit);
        if ($routerId !== null) {
            $q->where('online_sessions.router_id', $routerId);
        }

        return $q->get(['online_sessions.username', 'online_sessions.ip', 'online_sessions.caller_mac', 'online_sessions.uptime_sec', 'online_sessions.router_id', 'customers.name as customer', 'customers.id as customer_id'])
            ->map(fn (\stdClass $r): array => (array) $r)->all();
    }

    private function bump(int $connectionId, int $sessions, int $seconds): void
    {
        $date = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
        $db = DB::connection('tenant');
        $db->table('usage_daily')->insertOrIgnore(['connection_id' => $connectionId, 'usage_date' => $date]);
        $row = $db->table('usage_daily')->where('connection_id', $connectionId)->where('usage_date', $date);
        $row->clone()->increment('sessions', $sessions);
        $row->clone()->increment('online_seconds', $seconds);
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
