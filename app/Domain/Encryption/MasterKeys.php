<?php

declare(strict_types=1);

namespace App\Domain\Encryption;

use Illuminate\Encryption\Encrypter;

/**
 * Master keys wrap tenant data keys (docs/03 §৭). Kept outside the database, in env/KMS.
 * More than one can be configured so the master key can be rotated by re-wrapping.
 */
final class MasterKeys
{
    /** @param array<string, string> $keys id => raw 32-byte key */
    public function __construct(private readonly array $keys, private readonly string $activeId)
    {
        if (! isset($keys[$activeId])) {
            throw new EncryptionException("Active master key {$activeId} is not configured.");
        }
        foreach ($keys as $id => $key) {
            if (strlen($key) !== 32) {
                throw new EncryptionException("Master key {$id} must be 32 bytes.");
            }
        }
    }

    public function activeId(): string
    {
        return $this->activeId;
    }

    public function wrap(string $dataKey, ?string $id = null): string
    {
        return $this->encrypter($id ?? $this->activeId)->encryptString(base64_encode($dataKey));
    }

    public function unwrap(string $id, string $wrapped): string
    {
        $raw = base64_decode($this->encrypter($id)->decryptString($wrapped), true);
        if ($raw === false || strlen($raw) !== 32) {
            throw new EncryptionException('Unwrapped data key is malformed.');
        }

        return $raw;
    }

    private function encrypter(string $id): Encrypter
    {
        $key = $this->keys[$id] ?? throw new EncryptionException("Master key {$id} is not configured.");

        return new Encrypter($key, 'aes-256-gcm');
    }
}
