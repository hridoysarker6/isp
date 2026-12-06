<?php

declare(strict_types=1);

namespace App\Domain\Encryption;

use Closure;

/** Every tenant column that holds TenantCipher ciphertext registers here, so rotation can find it. */
final class EncryptedColumns
{
    /** @var list<array{table: string, keys: list<string>, column: string, after: ?Closure}> */
    private array $targets = [];

    /**
     * @param  list<string>  $keyColumns  columns that identify one row
     * @param  ?Closure  $after  called once after rows were rewritten (e.g. to drop a cache)
     */
    public function register(string $table, array $keyColumns, string $column, ?Closure $after = null): void
    {
        $this->targets[] = ['table' => $table, 'keys' => $keyColumns, 'column' => $column, 'after' => $after];
    }

    /** @return list<array{table: string, keys: list<string>, column: string, after: ?Closure}> */
    public function all(): array
    {
        return $this->targets;
    }
}
