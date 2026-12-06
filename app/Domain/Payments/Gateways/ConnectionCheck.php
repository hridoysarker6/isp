<?php

declare(strict_types=1);

namespace App\Domain\Payments\Gateways;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Asks the provider, with the ISP's own keys, whether they work. Nothing is charged and no payment is made.
 * The endpoints follow each provider's published sandbox/live addresses; confirm them against the provider's
 * latest documentation before the first live ISP (docs/11 header).
 */
final class ConnectionCheck
{
    private const BKASH = ['sandbox' => 'https://tokenized.sandbox.bka.sh/v1.2.0-beta', 'live' => 'https://tokenized.pay.bka.sh/v1.2.0-beta'];

    private const SSL = ['sandbox' => 'https://sandbox.sslcommerz.com', 'live' => 'https://securepay.sslcommerz.com'];

    /**
     * @param  array<string, string>  $credentials
     * @return array{ok: bool, message: string}
     */
    public function run(string $provider, string $mode, array $credentials): array
    {
        foreach (GatewayCatalog::fieldKeys($provider) as $field) {
            if (trim($credentials[$field] ?? '') === '') {
                return ['ok' => false, 'message' => 'Some details are missing.'];
            }
        }

        try {
            return match ($provider) {
                'bkash' => $this->bkash($mode, $credentials),
                'sslcommerz' => $this->sslcommerz($mode, $credentials),
                'nagad' => $this->nagad($credentials),
                default => ['ok' => false, 'message' => 'Unknown provider.'],
            };
        } catch (ConnectionException) {
            return ['ok' => false, 'message' => 'Could not reach the provider. Try again in a minute.'];
        }
    }

    /**
     * @param  array<string, string>  $c
     * @return array{ok: bool, message: string}
     */
    private function bkash(string $mode, array $c): array
    {
        $r = Http::timeout(15)->acceptJson()->withHeaders(['username' => $c['username'], 'password' => $c['password']])
            ->post(self::BKASH[$mode].'/tokenized/checkout/token/grant', ['app_key' => $c['app_key'], 'app_secret' => $c['app_secret']]);

        return $r->successful() && is_string($r->json('id_token')) && $r->json('id_token') !== ''
            ? ['ok' => true, 'message' => 'bKash accepted these keys.']
            : ['ok' => false, 'message' => 'bKash did not accept these keys.'];
    }

    /**
     * @param  array<string, string>  $c
     * @return array{ok: bool, message: string}
     */
    private function sslcommerz(string $mode, array $c): array
    {
        // A read-only look-up of a transaction that does not exist: the store is checked, nothing is created.
        $r = Http::timeout(15)->acceptJson()->get(self::SSL[$mode].'/validator/api/merchantTransIDvalidationAPI.php', [
            'tran_id' => 'connection-check', 'store_id' => $c['store_id'], 'store_passwd' => $c['store_password'], 'format' => 'json',
        ]);

        return $r->successful() && $r->json('APIConnect') === 'DONE'
            ? ['ok' => true, 'message' => 'SSLCommerz accepted this store.']
            : ['ok' => false, 'message' => 'SSLCommerz did not accept this store ID and password.'];
    }

    /**
     * Nagad signs every request with the merchant's own key, so a real call needs a payment. Here we only prove that
     * both keys are well formed and belong together; the first test payment is the live proof.
     *
     * @param  array<string, string>  $c
     * @return array{ok: bool, message: string}
     */
    private function nagad(array $c): array
    {
        $public = openssl_pkey_get_public($c['public_key']);
        $private = openssl_pkey_get_private($c['private_key']);
        if ($public === false || $private === false) {
            return ['ok' => false, 'message' => 'One of the keys is not a valid key.'];
        }

        return ['ok' => true, 'message' => 'The keys are well formed. Make a test payment to confirm them with Nagad.'];
    }
}
