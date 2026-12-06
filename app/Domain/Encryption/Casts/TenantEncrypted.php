<?php

declare(strict_types=1);

namespace App\Domain\Encryption\Casts;

use App\Domain\Encryption\TenantCipher;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * For tenant-database columns holding secrets (router, gateway, SMS keys, NID).
 *
 * @implements CastsAttributes<string, string>
 */
final class TenantEncrypted implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : app(TenantCipher::class)->decrypt((string) $value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : app(TenantCipher::class)->encrypt((string) $value);
    }
}
