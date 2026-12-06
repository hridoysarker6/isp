<?php

declare(strict_types=1);

namespace App\Domain\Network;

use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

/**
 * Compares what the router has with what we want. On a router we own, missing or switched-off
 * secrets are put right through the outbox; on a shadow/legacy router, and for anything we do
 * not recognise, we only raise a finding for the owner. We never delete a secret on our own.
 */
final class Reconciler
{
    public function __construct(
        private readonly NetworkDriver $driver,
        private readonly Routers $routers,
        private readonly NetworkCommands $commands,
        private readonly Authorizer $authorizer,
        private readonly ClockInterface $clock,
    ) {}

    /** @return array{open: int, fixed: int}|array{error: string} */
    public function run(int $routerId): array
    {
        $db = DB::connection('tenant');
        $router = $db->table('routers')->where('id', $routerId)->first();
        if ($router === null || $router->api_user_encrypted === null) {
            return ['error' => 'router not ready'];
        }
        try {
            $actual = collect($this->driver->secrets($this->routers->target($router)))->keyBy('name');
        } catch (RouterUnreachable $e) {
            return ['error' => $e->getMessage()]; // unknown is not "different": no findings from a failed read
        }
        $owned = $router->write_owner === 'new' && $router->mode === 'normal';
        $now = $this->now();
        $wanted = $db->table('connections')->join('packages', 'packages.id', '=', 'connections.package_id')
            ->where('connections.router_id', $routerId)->whereNotNull('connections.pppoe_username')
            ->get(['connections.id', 'connections.pppoe_username', 'connections.status', 'connections.state_version', 'packages.code']);

        $current = []; // finding keys that exist right now
        $fixed = 0;
        foreach ($wanted as $c) {
            $name = (string) $c->pppoe_username;
            if ($c->status !== 'active') {
                continue;
            }
            $a = $actual->get($name);
            if ($a === null) {
                $key = $this->raise($routerId, (int) $c->id, 'missing_secret', $name, ['username' => $name], null, $owned ? 'reverted' : 'alerted', $now);
                $current[$key] = true;
                if ($owned) {
                    $this->commands->enqueue($routerId, 'create_secret', ['username' => $name, 'profile' => NetworkSync::profileName((string) $c->code)], "recon:{$routerId}:{$c->id}:{$c->state_version}:create", (int) $c->id);
                    $fixed++;
                }
            } elseif ($a['disabled']) {
                $key = $this->raise($routerId, (int) $c->id, 'drift', $name, ['username' => $name, 'disabled' => false], ['username' => $name, 'disabled' => true], $owned ? 'reverted' : 'alerted', $now);
                $current[$key] = true;
                if ($owned) {
                    $this->commands->enqueue($routerId, 'enable_secret', ['username' => $name], "recon:{$routerId}:{$c->id}:{$c->state_version}:enable", (int) $c->id);
                    $fixed++;
                }
            }
        }
        $ourNames = $db->table('connections')->whereNotNull('pppoe_username')->pluck('pppoe_username')->flip();
        foreach ($actual as $name => $a) {
            if (! $ourNames->has($name)) {
                $current[$this->raise($routerId, null, 'unknown_secret', (string) $name, null, ['username' => $name, 'profile' => $a['profile']], 'alerted', $now)] = true;
            }
        }

        // anything raised earlier and no longer true has healed
        foreach ($db->table('reconcile_findings')->where('router_id', $routerId)->whereNull('resolved_at')->get() as $f) {
            if (! isset($current[$this->key($routerId, $f->kind, (string) (json_decode((string) ($f->desired ?? $f->actual), true)['username'] ?? ''))])) {
                $db->table('reconcile_findings')->where('id', $f->id)->update(['resolved_at' => $now]);
            }
        }

        return ['open' => count($current), 'fixed' => $fixed];
    }

    /** @return array<int, array{router: int, result: array<string, mixed>}> */
    public function runAll(): array
    {
        $out = [];
        foreach (DB::connection('tenant')->table('routers')->pluck('id') as $id) {
            $out[(int) $id] = ['router' => (int) $id, 'result' => $this->run((int) $id)];
        }

        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    public function findings(int $actorId, bool $openOnly = true): array
    {
        $this->authorizer->ensure($actorId, 'network.external_changes.view', readOnly: true);
        $q = DB::connection('tenant')->table('reconcile_findings')->join('routers', 'routers.id', '=', 'reconcile_findings.router_id')
            ->orderByDesc('reconcile_findings.id')->limit(200);
        if ($openOnly) {
            $q->whereNull('reconcile_findings.resolved_at');
        }

        return $q->get(['reconcile_findings.id', 'reconcile_findings.router_id', 'reconcile_findings.kind', 'reconcile_findings.desired', 'reconcile_findings.actual', 'reconcile_findings.action', 'reconcile_findings.detected_at', 'routers.name as router'])
            ->map(fn (\stdClass $r): array => (array) $r)->all();
    }

    /** The owner looked at it and accepts the router as it is. */
    public function adopt(int $actorId, int $findingId): void
    {
        $this->authorizer->ensure($actorId, 'network.external_changes.view');
        $n = DB::connection('tenant')->table('reconcile_findings')->where('id', $findingId)->whereNull('resolved_at')->update(['action' => 'adopted', 'resolved_at' => $this->now()]);
        if ($n === 0) {
            throw new PermissionException('Finding not found or already closed.');
        }
    }

    /**
     * @param  array<string, mixed>|null  $desired
     * @param  array<string, mixed>|null  $actual
     */
    private function raise(int $routerId, ?int $connId, string $kind, string $username, ?array $desired, ?array $actual, string $action, string $now): string
    {
        $db = DB::connection('tenant');
        $exists = $db->table('reconcile_findings')->where('router_id', $routerId)->where('kind', $kind)->whereNull('resolved_at')
            ->whereRaw("COALESCE(JSON_UNQUOTE(JSON_EXTRACT(desired, '$.username')), JSON_UNQUOTE(JSON_EXTRACT(actual, '$.username'))) = ?", [$username])->exists();
        if (! $exists) {
            $db->table('reconcile_findings')->insert([
                'router_id' => $routerId, 'connection_id' => $connId, 'kind' => $kind, 'desired' => $desired === null ? null : json_encode($desired),
                'actual' => $actual === null ? null : json_encode($actual), 'action' => $action, 'detected_at' => $now,
            ]);
        }

        return $this->key($routerId, $kind, $username);
    }

    private function key(int $routerId, string $kind, string $username): string
    {
        return "{$routerId}|{$kind}|{$username}";
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
