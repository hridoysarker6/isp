<?php

declare(strict_types=1);

namespace App\Domain\Sms;

use App\Domain\Events\Dto\EventEnvelope;
use App\Domain\Events\EventConsumer;
use Illuminate\Support\Facades\DB;

/** Turns billing outcomes into customer SMS. Only reads and queues; never writes a journal (docs/14 §8.2). */
final class SmsEventConsumer implements EventConsumer
{
    public function __construct(private readonly Messaging $messaging) {}

    public function name(): string
    {
        return 'sms.customer_notices';
    }

    public function handles(): array
    {
        return ['InvoiceIssued', 'PaymentCompleted', 'RechargeApplied'];
    }

    public function handle(EventEnvelope $event): void
    {
        $db = DB::connection('tenant');
        $p = $event->payload;
        switch ($event->name) {
            case 'InvoiceIssued':
                $inv = $db->table('invoices')->where('id', (int) $p['invoice_id'])->first();
                if ($inv !== null && $inv->type !== 'late_fee') {
                    $this->messaging->queue((int) $inv->customer_id, 'invoice_issued', ['invoice_no' => (string) $inv->invoice_no, 'amount' => $this->taka((int) $inv->total_minor), 'due' => (string) $inv->due_date], "evt:{$event->id}");
                }
                break;
            case 'PaymentCompleted':
                $pay = $db->table('payments')->where('id', (int) $p['payment_id'])->first();
                if ($pay !== null) {
                    $this->messaging->queue((int) $pay->customer_id, 'payment_received', ['amount' => $this->taka((int) $pay->amount_minor), 'receipt_no' => (string) $pay->receipt_no], "evt:{$event->id}", urgent: true);
                }
                break;
            case 'RechargeApplied':
                $conn = $db->table('connections')->where('id', (int) $p['connection_id'])->first();
                if ($conn !== null) {
                    $this->messaging->queue((int) $conn->customer_id, 'recharge_applied', ['expires' => (string) $p['period_end']], "evt:{$event->id}", urgent: true);
                }
                break;
        }
    }

    private function taka(int $minor): string
    {
        $whole = intdiv($minor, 100);
        $frac = $minor % 100;

        return $frac === 0 ? (string) $whole : $whole.'.'.str_pad((string) $frac, 2, '0', STR_PAD_LEFT);
    }
}
