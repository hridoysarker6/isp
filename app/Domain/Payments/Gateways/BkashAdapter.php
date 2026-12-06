<?php

declare(strict_types=1);

namespace App\Domain\Payments\Gateways;

use App\Domain\Permissions\PermissionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/** bKash tokenized checkout. Confirm the paths against bKash's latest documentation before the first live ISP. */
final class BkashAdapter implements GatewayAdapter
{
    private const BASE = ['sandbox' => 'https://tokenized.sandbox.bka.sh/v1.2.0-beta/tokenized/checkout', 'live' => 'https://tokenized.pay.bka.sh/v1.2.0-beta/tokenized/checkout'];

    public function code(): string
    {
        return 'bkash';
    }

    public function supportsCheckout(): bool
    {
        return true;
    }

    public function create(array $creds, string $mode, array $intent): array
    {
        $r = $this->client($creds, $mode)->post(self::BASE[$mode].'/create', [
            'mode' => '0011', 'payerReference' => $intent['customer_code'], 'callbackURL' => $intent['return_url'], 'amount' => Decimal::fromMinor($intent['amount_minor']),
            'currency' => 'BDT', 'intent' => 'sale', 'merchantInvoiceNumber' => $intent['uuid'],
        ]);
        $url = $r->json('bkashURL');
        $ref = $r->json('paymentID');
        if (! $r->successful() || ! is_string($url) || ! is_string($ref)) {
            throw new PermissionException('bKash could not start this payment. Please try again, or pay another way.');
        }

        return ['redirect_url' => $url, 'provider_ref' => $ref];
    }

    public function verify(array $creds, string $mode, array $intent, array $hint): array
    {
        $ref = $intent['provider_ref'] ?? ($hint['paymentID'] ?? null);
        if (! is_string($ref) || $ref === '') {
            return ['status' => 'failed', 'amount_minor' => 0, 'trx_id' => null, 'reason' => 'No bKash payment was started.'];
        }
        $client = $this->client($creds, $mode);
        // The customer came back as "success": ask bKash to take the money. If it was already taken, this answers with an error and we read the status instead.
        if (($hint['status'] ?? '') === 'success') {
            $client->post(self::BASE[$mode].'/execute', ['paymentID' => $ref]);
        }
        $r = $client->post(self::BASE[$mode].'/payment/status', ['paymentID' => $ref]);
        $state = (string) $r->json('transactionStatus');

        if ($state === 'Completed') {
            if ((string) $r->json('merchantInvoiceNumber') !== $intent['uuid'] || (string) $r->json('currency') !== 'BDT') {
                return ['status' => 'failed', 'amount_minor' => 0, 'trx_id' => null, 'reason' => 'bKash answered for a different payment.'];
            }

            return ['status' => 'completed', 'amount_minor' => Decimal::toMinor((string) $r->json('amount')), 'trx_id' => (string) $r->json('trxID'), 'reason' => null];
        }
        if (in_array($state, ['Initiated', 'Authorized', 'Pending'], true) && ! in_array($hint['status'] ?? '', ['failure', 'cancel'], true)) {
            return ['status' => 'pending', 'amount_minor' => 0, 'trx_id' => null, 'reason' => null];
        }

        return ['status' => 'failed', 'amount_minor' => 0, 'trx_id' => null, 'reason' => 'The payment was not completed.'];
    }

    public function event(Request $request): ?array
    {
        return null; // bKash sends the customer back to us; we ask bKash for the outcome. Nothing arrives here.
    }

    /** @param array<string, string> $creds */
    private function client(array $creds, string $mode): PendingRequest
    {
        $token = Http::timeout(15)->acceptJson()->withHeaders(['username' => $creds['username'], 'password' => $creds['password']])
            ->post(self::BASE[$mode].'/token/grant', ['app_key' => $creds['app_key'], 'app_secret' => $creds['app_secret']])->json('id_token');
        if (! is_string($token) || $token === '') {
            throw new PermissionException('bKash did not accept our keys. The ISP must check them.');
        }

        return Http::timeout(20)->acceptJson()->withHeaders(['Authorization' => $token, 'X-APP-Key' => $creds['app_key']]);
    }
}
