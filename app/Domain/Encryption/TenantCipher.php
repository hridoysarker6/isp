<?php

declare(strict_types=1);

namespace App\Domain\Encryption;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Encryption\Encrypter;

/**
 * Encrypts with the current tenant's active data key. The key version is part of the
 * ciphertext ("tk:{version}:{payload}"), so old data stays readable while it is re-encrypted.
 * Fails closed without a tenant context.
 */
final class TenantCipher
{
    public const PREFIX = 'tk:';

    public function __construct(private readonly TenantContext $context, private readonly DataKeyService $keys) {}

    public function encrypt(string $plain): string
    {
        $tenantId = $this->context->current()->id;
        $version = $this->keys->activeVersion($tenantId) ?? throw new EncryptionException('Tenant has no active data key.');

        return self::PREFIX.$version.':'.$this->encrypter($tenantId, $version)->encryptString($plain);
    }

    public function decrypt(string $stored): string
    {
        $tenantId = $this->context->current()->id;
        [$version, $payload] = self::split($stored);

        return $this->encrypter($tenantId, $version)->decryptString($payload);
    }

    public function version(string $stored): int
    {
        return self::split($stored)[0];
    }

    public static function isEncrypted(string $stored): bool
    {
        return str_starts_with($stored, self::PREFIX);
    }

    /** @return array{0: int, 1: string} */
    private static function split(string $stored): array
    {
        if (! self::isEncrypted($stored) || substr_count($stored, ':') < 2) {
            throw new EncryptionException('Value is not a tenant-encrypted payload.');
        }
        [, $version, $payload] = explode(':', $stored, 3);

        return [(int) $version, $payload];
    }

    private function encrypter(int $tenantId, int $version): Encrypter
    {
        return new Encrypter($this->keys->key($tenantId, $version), 'aes-256-gcm');
    }
}
