<?php

declare(strict_types=1);

namespace App\Domain\Encryption\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * For central-database secrets (e.g. tenants.db_password). Always the platform key,
 * even when a tenant context is active, so it never picks a tenant key by mistake (ADR-0002 #১২).
 *
 * @implements CastsAttributes<string, string>
 */
final class CentralEncrypted implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : Crypt::decryptString((string) $value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : Crypt::encryptString((string) $value);
    }
}
