<?php

declare(strict_types=1);

namespace App\Domain\Encryption;

use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

/**
 * One data key per tenant, versioned, wrapped by a master key (docs/08 tenant_data_keys).
 * Works on the central database only, so it is safe to call inside or outside a tenant context.
 */
final class DataKeyService
{
    /** @var array<string, string> "tenantId:version" => raw key (keys never change once written) */
    private array $plain = [];

    public function __construct(private readonly MasterKeys $master, private readonly ClockInterface $clock) {}

    /** Creates version 1 if the tenant has no key yet (idempotent for provisioning retries). */
    public function provision(Tenant $tenant): int
    {
        $existing = $this->activeVersion($tenant->id, false);
        if ($existing !== null) {
            return $existing;
        }

        return $this->insert($tenant->id, 1, 'active');
    }

    /** New active version; the old one becomes "retiring" until its data is re-encrypted. */
    public function rotate(Tenant $tenant): int
    {
        return DB::connection('central')->transaction(function () use ($tenant): int {
            $current = $this->activeVersion($tenant->id) ?? throw new EncryptionException('Tenant has no active data key.');
            DB::connection('central')->table('tenants')->where('id', $tenant->id)->lockForUpdate()->value('id');
            DB::connection('central')->table('tenant_data_keys')->where('tenant_id', $tenant->id)->where('version', $current)
                ->update(['status' => 'retiring']);

            return $this->insert($tenant->id, $current + 1, 'active');
        });
    }

    public function retire(int $tenantId, int $version): void
    {
        $active = $this->activeVersion($tenantId);
        if ($active === $version) {
            throw new EncryptionException('The active data key cannot be retired.');
        }
        DB::connection('central')->table('tenant_data_keys')->where('tenant_id', $tenantId)->where('version', $version)
            ->update(['status' => 'retired', 'retired_at' => $this->now()]);
    }

    public function activeVersion(int $tenantId, bool $required = true): ?int
    {
        $v = DB::connection('central')->table('tenant_data_keys')->where('tenant_id', $tenantId)->where('status', 'active')->value('version');
        if ($v === null && $required) {
            throw new EncryptionException("Tenant {$tenantId} has no active data key.");
        }

        return $v === null ? null : (int) $v;
    }

    /** @return list<int> versions that are not retired yet and not active */
    public function retiringVersions(int $tenantId): array
    {
        return array_values(DB::connection('central')->table('tenant_data_keys')->where('tenant_id', $tenantId)->where('status', 'retiring')
            ->orderBy('version')->pluck('version')->map(fn ($v): int => (int) $v)->all());
    }

    public function key(int $tenantId, int $version): string
    {
        $cacheKey = "{$tenantId}:{$version}";
        if (isset($this->plain[$cacheKey])) {
            return $this->plain[$cacheKey];
        }
        $row = DB::connection('central')->table('tenant_data_keys')->where('tenant_id', $tenantId)->where('version', $version)->first();
        if ($row === null) {
            throw new EncryptionException("Data key {$tenantId}/{$version} is not available (shredded or unknown).");
        }

        return $this->plain[$cacheKey] = $this->master->unwrap((string) $row->master_key_id, (string) $row->key_wrapped);
    }

    /** Re-wraps every key still wrapped by an older master key. Data stays untouched. */
    public function rewrapAll(): int
    {
        $n = 0;
        $active = $this->master->activeId();
        DB::connection('central')->table('tenant_data_keys')->where('master_key_id', '!=', $active)->orderBy('id')->each(function (object $row) use ($active, &$n): void {
            $raw = $this->master->unwrap((string) $row->master_key_id, (string) $row->key_wrapped);
            DB::connection('central')->table('tenant_data_keys')->where('id', $row->id)->update([
                'key_wrapped' => $this->master->wrap($raw, $active), 'master_key_id' => $active,
            ]);
            $n++;
        });

        return $n;
    }

    /** Crypto-shredding: without the wrapped keys the tenant's encrypted data cannot be read again. */
    public function shred(Tenant $tenant): void
    {
        DB::connection('central')->table('tenant_data_keys')->where('tenant_id', $tenant->id)->delete();
        foreach (array_keys($this->plain) as $k) {
            if (str_starts_with($k, $tenant->id.':')) {
                unset($this->plain[$k]);
            }
        }
    }

    private function insert(int $tenantId, int $version, string $status): int
    {
        $raw = random_bytes(32);
        DB::connection('central')->table('tenant_data_keys')->insert([
            'tenant_id' => $tenantId, 'version' => $version,
            'key_wrapped' => $this->master->wrap($raw), 'master_key_id' => $this->master->activeId(),
            'status' => $status, 'created_at' => $this->now(),
        ]);
        DB::connection('central')->table('tenants')->where('id', $tenantId)->update(['active_data_key_version' => $version]);
        $this->plain["{$tenantId}:{$version}"] = $raw;

        return $version;
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
