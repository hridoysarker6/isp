<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use Illuminate\Support\Facades\DB;
use stdClass;

/** Read side of billing for the screens: permission-checked, no writes. */
final class BillingViews
{
    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly Wallets $wallets,
    ) {}

    /** @return array<int, array<string, mixed>> */
    public function invoices(int $actorId, ?string $status = null, ?string $term = null, int $limit = 100): array
    {
        $this->authorizer->ensure($actorId, 'invoices.view', readOnly: true);
        $q = DB::connection('tenant')->table('invoices')->join('customers', 'customers.id', '=', 'invoices.customer_id');
        if ($status !== null && $status !== '') {
            $q->where('invoices.status', $status);
        }
        if ($term !== null && trim($term) !== '') {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim($term)).'%';
            $q->where(fn ($w) => $w->where('invoices.invoice_no', 'like', $like)->orWhere('customers.code', 'like', $like)->orWhere('customers.name', 'like', $like));
        }

        return $q->orderByDesc('invoices.id')->limit($limit)->get(['invoices.*', 'customers.code as customer_code', 'customers.name as customer_name'])
            ->map(fn (stdClass $r): array => [
                'id' => (int) $r->id, 'invoice_no' => $r->invoice_no, 'customer_id' => (int) $r->customer_id, 'customer_code' => $r->customer_code, 'customer_name' => $r->customer_name,
                'type' => $r->type, 'status' => $r->status, 'issue_date' => $r->issue_date, 'due_date' => $r->due_date, 'period_start' => $r->period_start, 'period_end' => $r->period_end,
                'total_minor' => (int) $r->total_minor, 'vat_minor' => (int) $r->vat_minor, 'paid_minor' => (int) $r->paid_minor, 'credited_minor' => (int) $r->credited_minor,
                'written_off_minor' => (int) $r->written_off_minor,
                'outstanding_minor' => in_array($r->status, ['void'], true) ? 0 : (int) $r->total_minor - (int) $r->paid_minor - (int) $r->credited_minor - (int) $r->written_off_minor,
            ])->all();
    }

    /** @return array<int, array<string, mixed>> */
    public function payments(int $actorId, int $limit = 100): array
    {
        $this->authorizer->ensure($actorId, 'payments.view', readOnly: true);

        return DB::connection('tenant')->table('payments')->join('customers', 'customers.id', '=', 'payments.customer_id')->join('money_accounts', 'money_accounts.id', '=', 'payments.money_account_id')
            ->orderByDesc('payments.id')->limit($limit)
            ->get(['payments.id', 'payments.receipt_no', 'payments.amount_minor', 'payments.method', 'payments.channel', 'payments.status', 'payments.trx_id', 'payments.received_at',
                'payments.wallet_minor', 'payments.refunded_minor', 'customers.code as customer_code', 'customers.name as customer_name', 'money_accounts.name as account'])
            ->map(fn (stdClass $r): array => (array) $r)->all();
    }

    /** @return array{customer: array<string, mixed>, wallet_minor: int, owed_minor: int, connections: array<int, array<string, mixed>>} */
    public function customerByCode(int $actorId, string $code): array
    {
        $this->authorizer->ensure($actorId, 'invoices.view', readOnly: true);
        $c = DB::connection('tenant')->table('customers')->whereRaw('LOWER(code) = ?', [mb_strtolower(trim($code))])->first() ?? throw new PermissionException('No customer with that code.');
        $connections = DB::connection('tenant')->table('connections')->join('packages', 'packages.id', '=', 'connections.package_id')->where('customer_id', $c->id)
            ->get(['connections.id', 'connections.pppoe_username', 'connections.billing_type', 'connections.status', 'connections.expires_on', 'packages.name as package'])
            ->map(fn (stdClass $r): array => (array) $r)->all();

        return ['customer' => ['id' => (int) $c->id, 'code' => $c->code, 'name' => $c->name, 'phone' => $c->phone],
            'wallet_minor' => $this->wallets->balance((int) $c->id), 'owed_minor' => $this->wallets->receivable((int) $c->id), 'connections' => $connections];
    }

    /** @return array<int, array<string, mixed>> */
    public function tellerSessions(int $actorId, int $limit = 10): array
    {
        $this->authorizer->ensure($actorId, 'payments.view', readOnly: true);

        return DB::connection('tenant')->table('teller_sessions')->join('money_accounts', 'money_accounts.id', '=', 'teller_sessions.money_account_id')
            ->orderByDesc('teller_sessions.id')->limit($limit)
            ->get(['teller_sessions.*', 'money_accounts.name as account'])->map(fn (stdClass $r): array => (array) $r)->all();
    }
}
