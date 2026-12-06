<?php

declare(strict_types=1);

namespace App\Domain\Payments\Gateways;

/**
 * The online payment providers an ISP can connect, and what each one needs from the ISP's own merchant account.
 * The page is drawn from this list, so adding a provider is one entry here plus one check in ConnectionCheck.
 */
final class GatewayCatalog
{
    public const MODES = ['sandbox', 'live'];

    /**
     * @return array<string, array{label: string, fields: array<string, array{label: string, secret: bool, multiline?: bool}>}>
     */
    public static function providers(): array
    {
        return [
            'bkash' => ['label' => 'bKash', 'fields' => [
                'username' => ['label' => 'Username', 'secret' => false],
                'password' => ['label' => 'Password', 'secret' => true],
                'app_key' => ['label' => 'App key', 'secret' => false],
                'app_secret' => ['label' => 'App secret', 'secret' => true],
            ]],
            'nagad' => ['label' => 'Nagad', 'fields' => [
                'merchant_id' => ['label' => 'Merchant ID', 'secret' => false],
                'merchant_number' => ['label' => 'Merchant number', 'secret' => false],
                'public_key' => ['label' => 'Nagad public key', 'secret' => false, 'multiline' => true],
                'private_key' => ['label' => 'Merchant private key', 'secret' => true, 'multiline' => true],
            ]],
            'sslcommerz' => ['label' => 'SSLCommerz', 'fields' => [
                'store_id' => ['label' => 'Store ID', 'secret' => false],
                'store_password' => ['label' => 'Store password', 'secret' => true],
            ]],
        ];
    }

    public static function exists(string $provider): bool
    {
        return isset(self::providers()[$provider]);
    }

    /** @return list<string> */
    public static function fieldKeys(string $provider): array
    {
        return array_keys(self::providers()[$provider]['fields'] ?? []);
    }

    public static function isSecret(string $provider, string $field): bool
    {
        return (bool) (self::providers()[$provider]['fields'][$field]['secret'] ?? true);
    }
}
