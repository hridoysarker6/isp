<?php

declare(strict_types=1);

namespace App\Domain\Payments\Gateways;

use Illuminate\Http\Request;

/**
 * One online payment provider, seen from our side (docs/11 §৩). An adapter only talks to the provider: it never
 * touches the ledger. The provider's own answer to verify() is the truth; callbacks and webhooks are hints.
 *
 * @phpstan-type Creds array<string, string>
 * @phpstan-type Intent array{uuid: string, amount_minor: int, customer_name: string, customer_code: string, customer_phone: string, customer_email: string, return_url: string, notify_url: ?string}
 */
interface GatewayAdapter
{
    public function code(): string;

    /** False for a provider that can be saved but not charged through yet. */
    public function supportsCheckout(): bool;

    /**
     * Opens a payment at the provider.
     *
     * @param  Creds  $creds
     * @param  Intent  $intent
     * @return array{redirect_url: string, provider_ref: string}
     */
    public function create(array $creds, string $mode, array $intent): array;

    /**
     * Asks the provider what really happened. `completed` means the money is ours.
     *
     * @param  Creds  $creds
     * @param  array{uuid: string, amount_minor: int, provider_ref: ?string}  $intent
     * @param  array<string, string>  $hint  whatever the browser or webhook carried; never trusted for the outcome
     * @return array{status: 'completed'|'pending'|'failed', amount_minor: int, trx_id: ?string, reason: ?string}
     */
    public function verify(array $creds, string $mode, array $intent, array $hint): array;

    /**
     * Reads a webhook into the reference of the intent it is about. Null when the request is not one we understand.
     *
     * @return array{event_id: string, merchant_ref: string, hint: array<string, string>}|null
     */
    public function event(Request $request): ?array;
}
