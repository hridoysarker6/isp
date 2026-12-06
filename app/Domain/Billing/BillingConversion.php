<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Moves one running connection between billing types (docs/10 §২১). Changing a tenant-wide setting never converts
 * existing connections silently; this is the explicit, previewed, audited way.
 */
final class BillingConversion
{
    public const TYPES = ['prepaid_invoice', 'postpaid', 'recharge'];

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly BusinessClock $clock,
    ) {}

    /**
     * What would change, without changing it.
     *
     * @return array{from: string, to: string, open_invoices: int, expires_on: ?string, next_bill_date: ?string, paid_until: ?string, note: string}
     */
    public function preview(int $actorId, int $connectionId, string $to): array
    {
        $this->authorizer->ensure($actorId, 'invoices.adjust', readOnly: true);

        return $this->plan($connectionId, $to);
    }

    public function convert(int $actorId, int $connectionId, string $to): void
    {
        $this->authorizer->ensure($actorId, 'invoices.adjust');
        DB::connection('tenant')->transaction(function () use ($actorId, $connectionId, $to): void {
            $db = DB::connection('tenant');
            $db->table('connections')->where('id', $connectionId)->lockForUpdate()->first() ?? throw new PermissionException('Unknown connection.');
            $p = $this->plan($connectionId, $to);
            $db->table('connections')->where('id', $connectionId)->update([
                'billing_type' => $to, 'expires_on' => $p['expires_on'], 'next_bill_date' => $p['next_bill_date'], 'paid_until' => $p['paid_until'], 'updated_at' => $this->clock->nowUtc(),
            ]);
            $this->audit->record($actorId, 'connection.billing_converted', 'allowed', 'connection', $connectionId, meta: ['from' => $p['from'], 'to' => $to]);
        });
    }

    /** @return array{from: string, to: string, open_invoices: int, expires_on: ?string, next_bill_date: ?string, paid_until: ?string, note: string} */
    private function plan(int $connectionId, string $to): array
    {
        if (! in_array($to, self::TYPES, true)) {
            throw new PermissionException('Unknown billing type.');
        }
        $db = DB::connection('tenant');
        $c = $db->table('connections')->where('id', $connectionId)->first() ?? throw new PermissionException('Unknown connection.');
        if ($c->billing_type === $to) {
            throw new PermissionException('The connection already uses this billing type.');
        }
        $today = $this->clock->today();
        $open = $db->table('invoices')->where('connection_id', $connectionId)->whereIn('status', ['issued', 'partial'])->count();
        $invoiceBased = fn (string $t): bool => $t !== 'recharge';

        if ($invoiceBased($c->billing_type) && $to === 'recharge') {
            // paid-up date becomes the last valid day; with nothing paid, the line needs a recharge today
            $expires = $c->paid_until ?? $today->subDay()->toDateString();

            return ['from' => $c->billing_type, 'to' => $to, 'open_invoices' => $open, 'expires_on' => (string) $expires, 'next_bill_date' => null, 'paid_until' => (string) $expires,
                'note' => $open > 0 ? 'Open invoices stay and are collected normally.' : 'No open invoices.'];
        }
        if ($c->billing_type === 'recharge' && $invoiceBased($to)) {
            $expires = $c->expires_on === null ? null : CarbonImmutable::parse((string) $c->expires_on);
            $next = $expires === null ? $today : $expires->addDay();

            return ['from' => $c->billing_type, 'to' => $to, 'open_invoices' => $open, 'expires_on' => null, 'next_bill_date' => $next->toDateString(), 'paid_until' => $expires?->toDateString(),
                'note' => 'Billing starts the day after the paid validity ends.'];
        }

        return ['from' => $c->billing_type, 'to' => $to, 'open_invoices' => $open, 'expires_on' => $c->expires_on, 'next_bill_date' => $c->next_bill_date, 'paid_until' => $c->paid_until,
            'note' => 'Only the timing of the invoice changes.'];
    }
}
