<?php

declare(strict_types=1);

namespace App\Domain\Service;

use App\Domain\Encryption\TenantCipher;
use App\Domain\Permissions\PermissionException;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

/**
 * The "বিল দিন" page a limited customer reaches from an SMS (docs/12 §৮). The link carries a signature, not a login:
 * it shows what is owed and where to pay, and lets the customer say "I have paid". It can change nothing else.
 */
final class PayLinks
{
    public function __construct(
        private readonly DueAssessor $assessor,
        private readonly Tickets $tickets,
        private readonly TenantCipher $cipher,
        private readonly TenantContext $context,
    ) {}

    public function url(string $connectionUuid): string
    {
        // These links are written into SMS by scheduled jobs, where there is no request to take the host from.
        $tenant = $this->context->current();
        $domain = DB::connection('central')->table('tenant_domains')->where('tenant_id', $tenant->id)->orderByDesc('is_primary')->value('domain')
            ?? $tenant->slug.'.'.config('tenancy.base_domain');
        $app = (array) parse_url((string) config('app.url'));
        $scheme = (string) ($app['scheme'] ?? 'https');
        URL::forceScheme($scheme);
        URL::forceRootUrl($scheme.'://'.$domain.(isset($app['port']) ? ':'.$app['port'] : ''));
        try {
            return URL::signedRoute('pay.show', ['uuid' => $connectionUuid]);
        } finally {
            URL::forceRootUrl(null);
            URL::forceScheme(null);
        }
    }

    public function claimUrl(string $connectionUuid): string
    {
        return URL::signedRoute('pay.claim', ['uuid' => $connectionUuid]);
    }

    /** @return array<string, mixed> */
    public function page(string $uuid): array
    {
        $db = DB::connection('tenant');
        $conn = $db->table('connections')->where('uuid', $uuid)->first() ?? throw new PermissionException('This link is not valid.');
        $customer = $db->table('customers')->where('id', $conn->customer_id)->first(['name', 'code']);
        $a = $this->assessor->assess($conn);
        $holds = $db->table('connection_holds')->where('connection_id', $conn->id)->whereNull('cleared_at')->pluck('reason_code')->all();
        $accounts = [];
        foreach ($db->table('money_accounts')->where('is_active', true)->whereIn('kind', ['bkash', 'nagad', 'rocket', 'bank'])->orderBy('code')->get() as $m) {
            $accounts[] = ['name' => (string) $m->name, 'kind' => (string) $m->kind, 'number' => $m->identifier_encrypted === null ? null : $this->cipher->decrypt((string) $m->identifier_encrypted)];
        }

        return [
            'name' => (string) ($customer->name ?? ''), 'code' => (string) ($customer->code ?? ''), 'level' => (string) $conn->service_level,
            'reason' => in_array('manual_admin', $holds, true) || in_array('abuse_legal', $holds, true) ? 'other' : (in_array('validity_expired', $holds, true) ? 'expired' : (in_array('billing_overdue', $holds, true) ? 'overdue' : null)),
            'owed_minor' => $this->owed((int) $conn->id),
            'expires_on' => $conn->expires_on, 'overdue_minor' => $a['overdue_minor'], 'accounts' => $accounts, 'claim_url' => $this->claimUrl($uuid),
        ];
    }

    /** What this connection still owes on open invoices, in poisha. */
    public function owed(int $connectionId): int
    {
        return (int) DB::connection('tenant')->table('invoices')->where('connection_id', $connectionId)->whereIn('status', ['issued', 'partial'])
            ->selectRaw('COALESCE(SUM(total_minor - paid_minor - credited_minor - written_off_minor), 0) as n')->value('n');
    }

    /** "I have paid": staff see it as a ticket with the transaction id, and match it by hand. */
    public function claim(string $uuid, string $trxId, string $method): void
    {
        $db = DB::connection('tenant');
        $conn = $db->table('connections')->where('uuid', $uuid)->first() ?? throw new PermissionException('This link is not valid.');
        if (! in_array($method, ['bkash', 'nagad', 'rocket', 'bank', 'cash'], true) || preg_match('/^[A-Za-z0-9]{6,20}$/', $trxId) !== 1) {
            throw new PermissionException('Check the transaction ID and try again.');
        }
        if ($db->table('tickets')->where('connection_id', $conn->id)->where('source', 'customer')->where('status', '!=', 'closed')->where('created_at', '>=', gmdate('Y-m-d H:i:s', time() - 3600))->count() >= 3) {
            throw new PermissionException('We already have your message. Please wait a little.');
        }
        $this->tickets->create(null, (int) $conn->customer_id, 'Customer says: payment made', "Method: {$method}\nTransaction ID: {$trxId}", 'billing', 'high', (int) $conn->id, 'customer');
    }
}
