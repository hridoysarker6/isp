<?php

declare(strict_types=1);

namespace App\Domain\Encryption;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** Re-encrypts old-version ciphertext under the active key, then retires drained versions. Runs in a tenant context. */
final class KeyRotator
{
    public function __construct(
        private readonly DataKeyService $keys,
        private readonly TenantCipher $cipher,
        private readonly EncryptedColumns $columns,
        private readonly TenantContext $context,
    ) {}

    /** @return int rows rewritten in this batch (0 = nothing left) */
    public function reencryptBatch(int $limit = 500): int
    {
        $tenantId = $this->context->current()->id;
        $active = $this->keys->activeVersion($tenantId);
        $db = DB::connection('tenant');
        $done = 0;

        foreach ($this->columns->all() as $t) {
            $rows = $db->table($t['table'])
                ->where($t['column'], 'like', TenantCipher::PREFIX.'%')
                ->where($t['column'], 'not like', TenantCipher::PREFIX.$active.':%')
                ->limit($limit - $done)->get([...$t['keys'], $t['column']]);

            $touched = false;
            foreach ($rows as $row) {
                $new = $this->cipher->encrypt($this->cipher->decrypt((string) $row->{$t['column']}));
                $where = [];
                foreach ($t['keys'] as $k) {
                    $where[$k] = $row->{$k};
                }
                // guard on the old value so a concurrent write is never overwritten
                $db->table($t['table'])->where($where)->where($t['column'], $row->{$t['column']})->update([$t['column'] => $new]);
                $done++;
                $touched = true;
            }
            if ($touched && $t['after'] !== null) {
                ($t['after'])();
            }
            if ($done >= $limit) {
                break;
            }
        }

        return $done;
    }

    /**
     * Marks a "retiring" version retired once no registered column uses it.
     *
     * @return list<int> retired versions
     */
    public function retireDrained(): array
    {
        $tenantId = $this->context->current()->id;
        $retired = [];
        foreach ($this->keys->retiringVersions($tenantId) as $version) {
            if ($this->countUsing($version) === 0) {
                $this->keys->retire($tenantId, $version);
                $retired[] = $version;
            }
        }

        return $retired;
    }

    public function countUsing(int $version): int
    {
        $n = 0;
        foreach ($this->columns->all() as $t) {
            $n += DB::connection('tenant')->table($t['table'])->where($t['column'], 'like', TenantCipher::PREFIX.$version.':%')->count();
        }

        return $n;
    }
}
