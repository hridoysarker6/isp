<?php

declare(strict_types=1);

namespace App\Domain\Payments\Gateways;

use App\Domain\Permissions\PermissionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/** SSLCommerz hosted checkout (cards, wallets, banking). Confirm the paths against SSLCommerz's latest documentation before the first live ISP. */
final class SslcommerzAdapter implements GatewayAdapter
{
    private const BASE = ['sandbox' => 'https://sandbox.sslcommerz.com', 'live' => 'https://securepay.sslcommerz.com'];

    public function code(): string
    {
        return 'sslcommerz';
    }

    public function supportsCheckout(): bool
    {
        return true;
    }

    public function create(array $creds, string $mode, array $intent): array
    {
        $r = Http::timeout(20)->acceptJson()->asForm()->post(self::BASE[$mode].'/gwprocess/v4/api.php', [
            'store_id' => $creds['store_id'], 'store_passwd' => $creds['store_password'], 'total_amount' => Decimal::fromMinor($intent['amount_minor']), 'currency' => 'BDT',
            'tran_id' => $intent['uuid'], 'success_url' => $intent['return_url'], 'fail_url' => $intent['return_url'], 'cancel_url' => $intent['return_url'],
            'ipn_url' => $intent['notify_url'] ?? '', 'cus_name' => $intent['customer_name'], 'cus_email' => $intent['customer_email'], 'cus_add1' => 'Bangladesh', 'cus_city' => 'Dhaka',
            'cus_country' => 'Bangladesh', 'cus_phone' => $intent['customer_phone'], 'shipping_method' => 'NO', 'product_name' => 'Internet bill', 'product_category' => 'service', 'product_profile' => 'non-physical-goods',
        ]);
        $url = $r->json('GatewayPageURL');
        if ($r->json('status') !== 'SUCCESS' || ! is_string($url) || $url === '') {
            throw new PermissionException('SSLCommerz could not start this payment. Please try again, or pay another way.');
        }

        return ['redirect_url' => $url, 'provider_ref' => (string) $r->json('sessionkey')];
    }

    public function verify(array $creds, string $mode, array $intent, array $hint): array
    {
        $auth = ['store_id' => $creds['store_id'], 'store_passwd' => $creds['store_password'], 'format' => 'json'];
        $valId = $hint['val_id'] ?? '';
        if ($valId !== '') {
            $r = Http::timeout(20)->acceptJson()->get(self::BASE[$mode].'/validator/api/validationserverAPI.php', $auth + ['val_id' => $valId]);
            $row = $r->json();
        } else {
            // no val_id (the customer closed the window, or we are polling): look the transaction up by our own reference
            $r = Http::timeout(20)->acceptJson()->get(self::BASE[$mode].'/validator/api/merchantTransIDvalidationAPI.php', $auth + ['tran_id' => $intent['uuid']]);
            $row = collect((array) $r->json('element'))->first(fn ($e) => in_array($e['status'] ?? '', ['VALID', 'VALIDATED'], true)) ?? (array) $r->json('element.0');
        }
        if (! is_array($row) || ($row['status'] ?? '') === '') {
            return ['status' => 'pending', 'amount_minor' => 0, 'trx_id' => null, 'reason' => null];
        }
        if (in_array($row['status'], ['VALID', 'VALIDATED'], true)) {
            if (($row['tran_id'] ?? '') !== $intent['uuid'] || ($row['currency_type'] ?? $row['currency'] ?? 'BDT') !== 'BDT') {
                return ['status' => 'failed', 'amount_minor' => 0, 'trx_id' => null, 'reason' => 'SSLCommerz answered for a different payment.'];
            }

            return ['status' => 'completed', 'amount_minor' => Decimal::toMinor((string) ($row['amount'] ?? '')), 'trx_id' => (string) ($row['bank_tran_id'] ?? $row['val_id'] ?? ''), 'reason' => null];
        }
        if (in_array($row['status'], ['PENDING', 'INITIATED'], true)) {
            return ['status' => 'pending', 'amount_minor' => 0, 'trx_id' => null, 'reason' => null];
        }

        return ['status' => 'failed', 'amount_minor' => 0, 'trx_id' => null, 'reason' => 'The payment was not completed.'];
    }

    public function event(Request $request): ?array
    {
        $ref = (string) $request->input('tran_id', '');
        if ($ref === '') {
            return null;
        }
        $valId = (string) $request->input('val_id', '');

        return ['event_id' => $valId !== '' ? $valId : $ref.'-'.(string) $request->input('status', ''), 'merchant_ref' => $ref, 'hint' => ['val_id' => $valId, 'status' => (string) $request->input('status', '')]];
    }
}
