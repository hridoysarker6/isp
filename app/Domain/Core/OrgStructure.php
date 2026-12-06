<?php

declare(strict_types=1);

namespace App\Domain\Core;

use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

/** Branch → Zone → POP. Customers and staff scopes hang off these. */
final class OrgStructure
{
    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
    ) {}

    public function createBranch(int $actorId, string $code, string $name, ?string $address = null): int
    {
        $this->authorizer->ensure($actorId, 'org.manage');
        $this->assertFree('branches', $code);
        $id = $this->insert('branches', ['code' => $code, 'name' => $name, 'address' => $address]);
        $this->audit->record($actorId, 'branch.created', 'allowed', 'branch', $id, meta: ['code' => $code]);

        return $id;
    }

    public function createZone(int $actorId, int $branchId, string $code, string $name): int
    {
        $this->authorizer->ensure($actorId, 'org.manage');
        if (! DB::connection('tenant')->table('branches')->where('id', $branchId)->where('is_active', true)->exists()) {
            throw new PermissionException('Unknown or inactive branch.');
        }
        $this->assertFree('zones', $code);
        $id = $this->insert('zones', ['branch_id' => $branchId, 'code' => $code, 'name' => $name]);
        $this->audit->record($actorId, 'zone.created', 'allowed', 'zone', $id, meta: ['code' => $code]);

        return $id;
    }

    public function createPop(int $actorId, int $zoneId, string $name, ?string $address = null, ?float $lat = null, ?float $lng = null): int
    {
        $this->authorizer->ensure($actorId, 'org.manage');
        if (! DB::connection('tenant')->table('zones')->where('id', $zoneId)->where('is_active', true)->exists()) {
            throw new PermissionException('Unknown or inactive zone.');
        }
        $id = $this->insert('pops', ['zone_id' => $zoneId, 'name' => $name, 'address' => $address, 'lat' => $lat, 'lng' => $lng]);
        $this->audit->record($actorId, 'pop.created', 'allowed', 'pop', $id);

        return $id;
    }

    /** @return array<int, array<string, mixed>> branches with their zones and POPs nested */
    public function tree(int $actorId): array
    {
        $this->authorizer->ensure($actorId, 'customers.view', readOnly: true);
        $db = DB::connection('tenant');
        $pops = $db->table('pops')->where('is_active', true)->orderBy('name')->get()->groupBy('zone_id');
        $zones = $db->table('zones')->where('is_active', true)->orderBy('name')->get()->groupBy('branch_id');

        return $db->table('branches')->where('is_active', true)->orderBy('name')->get()->map(fn ($b): array => [
            'id' => (int) $b->id, 'code' => $b->code, 'name' => $b->name, 'address' => $b->address,
            'zones' => ($zones[$b->id] ?? collect())->map(fn ($z): array => [
                'id' => (int) $z->id, 'code' => $z->code, 'name' => $z->name,
                'pops' => ($pops[$z->id] ?? collect())->map(fn ($p): array => ['id' => (int) $p->id, 'name' => $p->name, 'address' => $p->address])->values()->all(),
            ])->values()->all(),
        ])->values()->all();
    }

    private function assertFree(string $table, string $code): void
    {
        if (DB::connection('tenant')->table($table)->where('code', $code)->exists()) {
            throw new PermissionException("Code {$code} is already used.");
        }
    }

    /** @param array<string, mixed> $row */
    private function insert(string $table, array $row): int
    {
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');

        return (int) DB::connection('tenant')->table($table)->insertGetId($row + ['is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
    }
}
