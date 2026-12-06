<?php

declare(strict_types=1);

namespace App\Domain\Service;

use App\Domain\Events\Dto\EventEnvelope;
use App\Domain\Events\EventConsumer;

/** Money in means the line is looked at again, at once (docs/12 §৪, §৭). Reads the event, never writes a journal. */
final class ServiceEventConsumer implements EventConsumer
{
    public function __construct(private readonly Reactivation $reactivation) {}

    public function name(): string
    {
        return 'service.reactivation';
    }

    public function handles(): array
    {
        return ['PaymentCompleted', 'RechargeApplied', 'InvoiceIssued'];
    }

    public function handle(EventEnvelope $event): void
    {
        $p = $event->payload;
        match ($event->name) {
            'PaymentCompleted', 'InvoiceIssued' => $this->reactivation->forCustomer((int) $p['customer_id'], $event->name === 'PaymentCompleted' ? 'payment' : 'invoice'),
            'RechargeApplied' => $this->reactivation->maintain((int) $p['connection_id'], 'recharge'),
            default => null,
        };
    }
}
