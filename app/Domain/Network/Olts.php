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

/** The ISP's OLTs and the ONUs read from them. Setting up needs `olt.manage`; looking needs `olt.view`. */
final class Olts
{
    public const FILTERS = ['all', 'offline', 'weak'];

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly TenantCipher $cipher,
        private readonly OltPoller $poller,
        private readonly ClockInterface $clock,
    ) {}

    /** @param array<string, mixed> $d */
    public function create(int $actorId, array $d): int
    {
        $this->authorizer->ensure($actorId, 'olt.manage');
        $name = trim((string) ($d['name'] ?? ''));
        $community = (string) ($d['community'] ?? '');
        if ($name === '' || $community === '' || strlen($community) > 120) {
            throw new PermissionException('Give the OLT a name and its SNMP read community.');
        }
        $host = $this->host((string) ($d['host'] ?? ''));
        $port = (int) ($d['port'] ?? 161);
        if ($port < 1 || $port > 65535) {
            throw new PermissionException('Enter a valid port.');
        }
        $oids = [];
        foreach (['oid_serial', 'oid_status', 'oid_rx'] as $k) {
            $oids[$k] = $this->oid((string) ($d[$k] ?? ''));
        }
        $oidName = trim((string) ($d['oid_name'] ?? '')) === '' ? null : $this->oid((string) $d['oid_name']);
        $divisor = (int) ($d['rx_divisor'] ?? 100);
        $weak = (int) round(((float) ($d['weak_dbm'] ?? -27)) * 100);
        if ($divisor < 1 || $divisor > 100000 || $weak < -4500 || $weak > 0) {
            throw new PermissionException('Check the power divisor and the weak-signal level.');
        }
        $db = DB::connection('tenant');
        if ($db->table('olts')->where('name', $name)->exists()) {
            throw new PermissionException('An OLT with this name already exists.');
        }
        $popId = isset($d['pop_id']) && $d['pop_id'] !== '' ? (int) $d['pop_id'] : null;
        if ($popId !== null && ! $db->table('pops')->where('id', $popId)->exists()) {
            throw new PermissionException('Unknown POP.');
        }
        $now = $this->now();
        $id = (int) $db->table('olts')->insertGetId([
            'name' => mb_substr($name, 0, 80), 'vendor' => isset($d['vendor']) && trim((string) $d['vendor']) !== '' ? mb_substr(trim((string) $d['vendor']), 0, 40) : null,
            'host' => $host, 'port' => $port, 'community_encrypted' => $this->cipher->encrypt($community), 'pop_id' => $popId,
            'oid_serial' => $oids['oid_serial'], 'oid_status' => $oids['oid_status'], 'oid_rx' => $oids['oid_rx'], 'oid_name' => $oidName,
            'online_value' => (int) ($d['online_value'] ?? 1), 'rx_divisor' => $divisor, 'weak_centi_dbm' => $weak, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->audit->record($actorId, 'olt.created', 'allowed', 'olt', $id, meta: ['name' => $name, 'host' => $host]);

        return $id;
    }

    public function setActive(int $actorId, int $id, bool $active): void
    {
        $this->authorizer->ensure($actorId, 'olt.manage');
        if (DB::connection('tenant')->table('olts')->where('id', $id)->update(['is_active' => $active, 'updated_at' => $this->now()]) === 0) {
            throw new PermissionException('Unknown OLT.');
        }
        $this->audit->record($actorId, $active ? 'olt.enabled' : 'olt.disabled', 'allowed', 'olt', $id);
    }

    public function changeCommunity(int $actorId, int $id, string $community): void
    {
        $this->authorizer->ensure($actorId, 'olt.manage');
        if ($community === '' || strlen($community) > 120) {
            throw new PermissionException('Enter the SNMP read community.');
        }
        if (DB::connection('tenant')->table('olts')->where('id', $id)->update(['community_encrypted' => $this->cipher->encrypt($community), 'updated_at' => $this->now()]) === 0) {
            throw new PermissionException('Unknown OLT.');
        }
        $this->audit->record($actorId, 'olt.community_changed', 'allowed', 'olt', $id);
    }

    /** @return array{onus: int, online: int, offline: int, weak: int, events: int}|array{error: string} */
    public function pollNow(int $actorId, int $id): array
    {
        $this->authorizer->ensure($actorId, 'olt.manage');
        $this->audit->record($actorId, 'olt.polled', 'allowed', 'olt', $id);

        return $this->poller->poll($id);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(int $actorId): array
    {
        $this->authorizer->ensure($actorId, 'olt.view', readOnly: true);
        $db = DB::connection('tenant');

        return array_values($db->table('olts')->leftJoin('pops', 'pops.id', '=', 'olts.pop_id')->orderBy('olts.name')->get(['olts.*', 'pops.name as pop'])
            ->map(function (stdClass $o) use ($db): array {
                $c = $db->table('onus')->where('olt_id', $o->id)->selectRaw("COUNT(*) as total, SUM(status = 'online') as online, SUM(status = 'offline') as offline, SUM(`signal` = 'weak') as weak")->first();

                return $this->row($o, $c);
            })->all());
    }

    /**
     * ONUs, worst first. A unit that is also in the inventory as installed shows which customer it is at.
     *
     * @return list<array<string, mixed>>
     */
    public function onus(int $actorId, ?int $oltId = null, string $filter = 'all', ?string $search = null, int $limit = 300): array
    {
        $this->authorizer->ensure($actorId, 'olt.view', readOnly: true);
        $q = DB::connection('tenant')->table('onus')->join('olts', 'olts.id', '=', 'onus.olt_id')
            ->leftJoin('inventory_serials', 'inventory_serials.serial', '=', 'onus.serial')->leftJoin('customers', 'customers.id', '=', 'inventory_serials.customer_id');
        if ($oltId !== null) {
            $q->where('onus.olt_id', $oltId);
        }
        if ($filter === 'offline') {
            $q->where('onus.status', 'offline');
        } elseif ($filter === 'weak') {
            $q->where('onus.signal', 'weak');
        }
        if ($search !== null && trim($search) !== '') {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim($search)).'%';
            $q->where(fn ($w) => $w->where('onus.serial', 'like', $like)->orWhere('onus.label', 'like', $like)->orWhere('customers.name', 'like', $like));
        }

        return array_values($q->orderByRaw("onus.status = 'offline' DESC, onus.`signal` = 'weak' DESC, onus.rx_centi_dbm ASC")->limit(max(1, min($limit, 500)))
            ->get(['onus.*', 'olts.name as olt', 'customers.id as customer_id', 'customers.name as customer'])
            ->map(fn (stdClass $r): array => [
                'id' => (int) $r->id, 'olt' => (string) $r->olt, 'serial' => (string) $r->serial, 'label' => $r->label, 'status' => (string) $r->status,
                'rx_dbm' => $r->rx_centi_dbm === null ? null : round(((int) $r->rx_centi_dbm) / 100, 2), 'signal' => (string) $r->signal,
                'last_seen_at' => $r->last_seen_at, 'offline_since' => $r->offline_since,
                'customer_id' => $r->customer_id === null ? null : (int) $r->customer_id, 'customer' => $r->customer,
            ])->all());
    }

    /** @return array<string, mixed> */
    private function row(stdClass $o, ?stdClass $c): array
    {
        return ['id' => (int) $o->id, 'name' => (string) $o->name, 'vendor' => $o->vendor, 'host' => (string) $o->host, 'port' => (int) $o->port, 'pop' => $o->pop,
            'is_active' => (bool) $o->is_active, 'status' => (string) $o->status, 'last_polled_at' => $o->last_polled_at, 'last_error' => $o->last_error,
            'weak_dbm' => round(((int) $o->weak_centi_dbm) / 100, 2), 'onus' => (int) ($c->total ?? 0), 'online' => (int) ($c->online ?? 0),
            'offline' => (int) ($c->offline ?? 0), 'weak' => (int) ($c->weak ?? 0)];
    }

    /** An IPv4 address of a device in the ISP's own network; never this server, link-local or multicast addresses. */
    private function host(string $host): string
    {
        $host = trim($host);
        $long = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false ? false : ip2long($host);
        if ($long === false || $long === 0 || ($long >> 24) === 127 || ($long >> 16) === 0xA9FE || ($long >> 28) >= 0xE) {
            throw new PermissionException('Enter the OLT\'s IPv4 address in your network.');
        }

        return $host;
    }

    private function oid(string $oid): string
    {
        $oid = ltrim(trim($oid), '.');
        if (preg_match('/^\d+(\.\d+){5,30}$/', $oid) !== 1) {
            throw new PermissionException('An OID looks like 1.3.6.1.4.1.… (numbers and dots).');
        }

        return $oid;
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
