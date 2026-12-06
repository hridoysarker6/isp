<?php

declare(strict_types=1);

namespace App\Domain\Network;

use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

/** "Who had this IP (and port) at this time?" (docs/08, compliance). Every question is recorded, none can be deleted. */
final class IpLog
{
    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
    ) {}

    /** Bind a private address (or CIDR) to a public IP and port block. An older mapping for the same private range is closed, not deleted. */
    public function addMapping(int $actorId, int $routerId, string $privateIp, string $publicIp, int $portStart, int $portEnd, ?string $from = null): int
    {
        $this->authorizer->ensure($actorId, 'network.settings');
        if (! $this->validIp($publicIp) || ! $this->validPrivate($privateIp)) {
            throw new PermissionException('Enter valid IP addresses.');
        }
        if ($portStart < 1 || $portEnd > 65535 || $portStart > $portEnd) {
            throw new PermissionException('Port range must be within 1-65535, start first.');
        }
        $db = DB::connection('tenant');
        if (! $db->table('routers')->where('id', $routerId)->exists()) {
            throw new PermissionException('Router not found.');
        }
        $at = $from ?? $this->now();
        $db->table('cgnat_mappings')->where('router_id', $routerId)->where('private_ip', $privateIp)->whereNull('effective_to')->update(['effective_to' => $at]);
        $id = (int) $db->table('cgnat_mappings')->insertGetId([
            'router_id' => $routerId, 'private_ip' => $privateIp, 'public_ip' => $publicIp, 'port_start' => $portStart, 'port_end' => $portEnd, 'effective_from' => $at,
        ]);
        $this->audit->record($actorId, 'cgnat.mapping_added', 'allowed', 'router', $routerId, meta: ['private' => $privateIp, 'public' => $publicIp, 'ports' => "{$portStart}-{$portEnd}"]);

        return $id;
    }

    /** @return array<int, array<string, mixed>> */
    public function mappings(int $actorId): array
    {
        $this->authorizer->ensure($actorId, 'compliance.ip_lookup', readOnly: true);

        return DB::connection('tenant')->table('cgnat_mappings')->join('routers', 'routers.id', '=', 'cgnat_mappings.router_id')
            ->orderByDesc('cgnat_mappings.id')->limit(200)
            ->get(['cgnat_mappings.id', 'routers.name as router', 'cgnat_mappings.private_ip', 'cgnat_mappings.public_ip', 'cgnat_mappings.port_start', 'cgnat_mappings.port_end', 'cgnat_mappings.effective_from', 'cgnat_mappings.effective_to'])
            ->map(fn (\stdClass $r): array => (array) $r)->all();
    }

    /**
     * @param  string  $at  UTC "Y-m-d H:i:s"
     * @return array<int, array{connection_id: ?int, username: ?string, ip: ?string, started_at: string, ended_at: ?string, customer: ?string}>
     */
    public function lookup(int $actorId, string $ip, ?int $port, string $at, string $reason): array
    {
        $this->authorizer->ensure($actorId, 'compliance.ip_lookup');
        if (trim($reason) === '') {
            throw new PermissionException('A reason is required for every IP lookup.');
        }
        if (! $this->validIp($ip) || \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $at) === false) {
            throw new PermissionException('Enter a valid IP and time (YYYY-MM-DD HH:MM:SS, UTC).');
        }
        $db = DB::connection('tenant');
        $privates = [$ip];
        if ($port !== null) {
            $privates = [];
            $maps = $db->table('cgnat_mappings')->where('public_ip', $ip)->where('port_start', '<=', $port)->where('port_end', '>=', $port)
                ->where('effective_from', '<=', $at)->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $at))->pluck('private_ip');
            foreach ($maps as $m) {
                $privates[] = (string) $m;
            }
        }
        $rows = [];
        if ($privates !== []) {
            $rows = $db->table('session_history')->leftJoin('connections', 'connections.id', '=', 'session_history.connection_id')
                ->leftJoin('customers', 'customers.id', '=', 'connections.customer_id')
                ->where('session_history.started_at', '<=', $at)->where(fn ($q) => $q->whereNull('session_history.ended_at')->orWhere('session_history.ended_at', '>=', $at))
                ->get(['session_history.connection_id', 'session_history.username', 'session_history.ip', 'session_history.started_at', 'session_history.ended_at', 'customers.name as customer'])
                ->filter(fn (\stdClass $r): bool => $this->matches((string) $r->ip, $privates))->values()
                ->map(fn (\stdClass $r): array => ['connection_id' => $r->connection_id === null ? null : (int) $r->connection_id, 'username' => $r->username, 'ip' => $r->ip, 'started_at' => $r->started_at, 'ended_at' => $r->ended_at, 'customer' => $r->customer])->all();
        }
        $db->table('compliance_lookups')->insert([
            'user_id' => $actorId, 'query' => json_encode(['ip' => $ip, 'port' => $port, 'at' => $at]), 'reason' => mb_substr($reason, 0, 255),
            'result_connection_ids' => json_encode(array_values(array_filter(array_column($rows, 'connection_id')))), 'created_at' => $this->now(),
        ]);

        return $rows;
    }

    /** @param list<string> $privates single addresses or CIDR blocks */
    private function matches(string $ip, array $privates): bool
    {
        foreach ($privates as $p) {
            if ($p === $ip || (str_contains($p, '/') && $this->inCidr($ip, $p))) {
                return true;
            }
        }

        return false;
    }

    private function inCidr(string $ip, string $cidr): bool
    {
        [$net, $bits] = explode('/', $cidr);
        $a = ip2long($ip);
        $b = ip2long($net);
        if ($a === false || $b === false || (int) $bits < 0 || (int) $bits > 32) {
            return false;
        }
        $mask = (int) $bits === 0 ? 0 : (-1 << (32 - (int) $bits)) & 0xFFFFFFFF;

        return ($a & $mask) === ($b & $mask);
    }

    private function validIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP) !== false;
    }

    private function validPrivate(string $v): bool
    {
        if (str_contains($v, '/')) {
            [$ip, $bits] = explode('/', $v, 2);

            return $this->validIp($ip) && ctype_digit($bits) && (int) $bits <= 32;
        }

        return $this->validIp($v);
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
