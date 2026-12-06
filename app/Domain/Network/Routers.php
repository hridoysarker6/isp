<?php

declare(strict_types=1);

namespace App\Domain\Network;

use App\Domain\Encryption\TenantCipher;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;
use stdClass;

/** Router records: create, edit, rotate credentials, test the connection, and say who may write to it. */
final class Routers
{
    public const TYPES = ['mikrotik', 'bdcom', 'huawei', 'radius'];

    public const CONNECTIVITY = ['vpn', 'public_api'];

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly TenantCipher $cipher,
        private readonly NetworkDriver $driver,
        private readonly ClockInterface $clock,
    ) {}

    /** @return array<int, array<string, mixed>> credentials are never part of this */
    public function list(int $actorId): array
    {
        $this->authorizer->ensure($actorId, 'routers.view', readOnly: true);
        $now = $this->now();

        return DB::connection('tenant')->table('routers')->leftJoin('pops', 'pops.id', '=', 'routers.pop_id')
            ->orderBy('routers.name')
            ->get(['routers.*', 'pops.name as pop_name'])
            ->map(fn (stdClass $r): array => [
                'id' => (int) $r->id, 'name' => $r->name, 'type' => $r->type, 'host' => $r->host, 'port' => (int) $r->port, 'use_ssl' => (bool) $r->use_ssl,
                'connectivity' => $r->connectivity, 'pop_id' => $r->pop_id === null ? null : (int) $r->pop_id, 'pop_name' => $r->pop_name,
                'status' => $r->status, 'last_seen_at' => $r->last_seen_at, 'ros_version' => $r->ros_version,
                'write_owner' => $r->write_owner, 'mode' => $r->mode, 'notes' => $r->notes,
                'breaker_open' => $r->breaker_open_until !== null && $r->breaker_open_until > $now,
                'has_credentials' => $r->api_user_encrypted !== null,
                'pending_commands' => (int) DB::connection('tenant')->table('network_commands')->where('router_id', $r->id)->whereIn('status', ['pending', 'running'])->count(),
            ])->all();
    }

    /** @param array<string, mixed> $d */
    public function create(int $actorId, array $d): int
    {
        $this->authorizer->ensure($actorId, 'routers.manage');
        $name = trim((string) ($d['name'] ?? ''));
        $host = trim((string) ($d['host'] ?? ''));
        if ($name === '' || $host === '') {
            throw new PermissionException('Name and host are required.');
        }
        $type = (string) ($d['type'] ?? 'mikrotik');
        $conn = (string) ($d['connectivity'] ?? 'vpn');
        if (! in_array($type, self::TYPES, true) || ! in_array($conn, self::CONNECTIVITY, true)) {
            throw new PermissionException('Unknown router type or connectivity.');
        }
        $ssl = (bool) ($d['use_ssl'] ?? true);
        if ($conn === 'public_api' && ! $ssl) {
            throw new PermissionException('A router on a public address must use API-SSL; plain API is never allowed.');
        }
        if (DB::connection('tenant')->table('routers')->where('name', $name)->exists()) {
            throw new PermissionException('A router with this name already exists.');
        }
        $user = (string) ($d['api_user'] ?? '');
        $pass = (string) ($d['api_password'] ?? '');
        $now = $this->now();
        $id = (int) DB::connection('tenant')->table('routers')->insertGetId([
            'name' => $name, 'type' => $type, 'host' => $host, 'port' => (int) ($d['port'] ?? ($ssl ? 8729 : 8728)), 'use_ssl' => $ssl,
            'connectivity' => $conn, 'pop_id' => $d['pop_id'] ?? null, 'notes' => $d['notes'] ?? null,
            'api_user_encrypted' => $user === '' ? null : $this->cipher->encrypt($user),
            'api_password_encrypted' => $pass === '' ? null : $this->cipher->encrypt($pass),
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->audit->record($actorId, 'router.created', 'allowed', 'router', $id, meta: ['name' => $name, 'host' => $host]);

        return $id;
    }

    /** @param array<string, mixed> $d only host, port, use_ssl, pop_id, notes, name are editable here */
    public function update(int $actorId, int $id, array $d): void
    {
        $this->authorizer->ensure($actorId, 'routers.manage');
        $row = $this->find($id);
        $set = array_intersect_key($d, array_flip(['name', 'host', 'port', 'use_ssl', 'pop_id', 'notes']));
        if ($set === []) {
            return;
        }
        if ($row->connectivity === 'public_api' && ($set['use_ssl'] ?? true) === false) {
            throw new PermissionException('A router on a public address must use API-SSL; plain API is never allowed.');
        }
        DB::connection('tenant')->table('routers')->where('id', $id)->update($set + ['updated_at' => $this->now()]);
        $this->audit->record($actorId, 'router.updated', 'allowed', 'router', $id, meta: ['fields' => array_keys($set)]);
    }

    public function rotateCredentials(int $actorId, int $id, string $user, #[\SensitiveParameter] string $password): void
    {
        $this->authorizer->ensure($actorId, 'routers.credentials.rotate');
        $this->find($id);
        if ($user === '' || $password === '') {
            throw new PermissionException('User and password are required.');
        }
        DB::connection('tenant')->table('routers')->where('id', $id)->update([
            'api_user_encrypted' => $this->cipher->encrypt($user), 'api_password_encrypted' => $this->cipher->encrypt($password),
            'failure_streak' => 0, 'breaker_open_until' => null, 'updated_at' => $this->now(),
        ]);
        $this->audit->record($actorId, 'router.credentials_rotated', 'allowed', 'router', $id);
    }

    /** @return array{ok: bool, version: ?string, error: ?string} */
    public function testConnection(int $actorId, int $id): array
    {
        $this->authorizer->ensure($actorId, 'routers.manage');
        $row = $this->find($id);
        $now = $this->now();
        try {
            $probe = $this->driver->probe($this->target($row));
        } catch (RouterUnreachable $e) {
            DB::connection('tenant')->table('routers')->where('id', $id)->update(['status' => 'down', 'updated_at' => $now]);
            $this->audit->record($actorId, 'router.tested', 'allowed', 'router', $id, meta: ['ok' => false]);

            return ['ok' => false, 'version' => null, 'error' => $e->getMessage()];
        }
        DB::connection('tenant')->table('routers')->where('id', $id)->update(['status' => 'up', 'last_seen_at' => $now, 'ros_version' => $probe->version, 'failure_streak' => 0, 'breaker_open_until' => null, 'updated_at' => $now]);
        $this->audit->record($actorId, 'router.tested', 'allowed', 'router', $id, meta: ['ok' => true, 'version' => $probe->version]);

        return ['ok' => true, 'version' => $probe->version, 'error' => null];
    }

    /** Shadow: commands are only logged. Normal: they run, but only if we also own writes (write_owner = new). */
    public function setMode(int $actorId, int $id, string $mode): void
    {
        $this->authorizer->ensure($actorId, 'migration.run');
        $this->find($id);
        if (! in_array($mode, ['normal', 'shadow'], true)) {
            throw new PermissionException('Mode must be normal or shadow.');
        }
        DB::connection('tenant')->table('routers')->where('id', $id)->update(['mode' => $mode, 'updated_at' => $this->now()]);
        $this->audit->record($actorId, 'router.mode_changed', 'allowed', 'router', $id, meta: ['mode' => $mode]);
    }

    /** Handing writes to us is the cutover moment: audited, and only for a router that is out of shadow and reachable. */
    public function setWriteOwner(int $actorId, int $id, string $owner): void
    {
        $this->authorizer->ensure($actorId, 'migration.run');
        $row = $this->find($id);
        if (! in_array($owner, ['legacy', 'new'], true)) {
            throw new PermissionException('Write owner must be legacy or new.');
        }
        if ($owner === 'new' && ($row->mode !== 'normal' || $row->status !== 'up')) {
            throw new PermissionException('Take the router out of shadow mode and test the connection before this system writes to it.');
        }
        DB::connection('tenant')->table('routers')->where('id', $id)->update(['write_owner' => $owner, 'updated_at' => $this->now()]);
        $this->audit->record($actorId, 'router.write_owner_changed', 'allowed', 'router', $id, meta: ['from' => $row->write_owner, 'to' => $owner]);
    }

    public function target(stdClass $row): RouterTarget
    {
        if ($row->api_user_encrypted === null || $row->api_password_encrypted === null) {
            throw new RouterUnreachable('No API credentials saved for this router.');
        }

        return new RouterTarget((int) $row->id, (string) $row->type, (string) $row->host, (int) $row->port, (bool) $row->use_ssl,
            $this->cipher->decrypt((string) $row->api_user_encrypted), $this->cipher->decrypt((string) $row->api_password_encrypted));
    }

    public function find(int $id): stdClass
    {
        return DB::connection('tenant')->table('routers')->where('id', $id)->first() ?? throw new PermissionException('Router not found.');
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
