<?php

declare(strict_types=1);

namespace App\Domain\Core;

use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\ScopedQuery;
use Generator;
use Illuminate\Support\Facades\DB;

/** Full customer export (one row per connection) so the ISP can always take its data away. Needs step-up and is audited. */
final class DataExport
{
    public const HEADER = ['customer_code', 'name', 'phone', 'phone_alt', 'email', 'address', 'area', 'status', 'joined_at', 'tags', 'package', 'pppoe_username', 'connection_status', 'billing_type', 'paid_until', 'legacy_due_minor'];

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly ScopedQuery $scoped,
    ) {}

    /** @return Generator<int, list<string>> header first, then one line per connection; reads in pages so memory stays flat */
    public function customers(int $actorId): Generator
    {
        $this->authorizer->ensure($actorId, 'customers.export');
        $this->audit->record($actorId, 'customers.exported', 'allowed', 'customer', null, via: 'web');

        return $this->rows($actorId);
    }

    /** @return Generator<int, list<string>> */
    private function rows(int $actorId): Generator
    {
        $header = self::HEADER;
        yield $header;

        $db = DB::connection('tenant');
        $due = $db->table('migration_balances')->selectRaw('customer_id, SUM(amount_minor) as s')->groupBy('customer_id')->pluck('s', 'customer_id');
        $last = 0;
        while (true) {
            $q = $db->table('customers')->where('id', '>', $last)->orderBy('id')->limit(1000);
            $this->scoped->apply($q, $actorId, 'customers.export');
            $rows = $q->get();
            if ($rows->isEmpty()) {
                return;
            }
            $conns = $db->table('connections')->join('packages', 'packages.id', '=', 'connections.package_id')
                ->whereIn('connections.customer_id', $rows->pluck('id')->all())
                ->get(['connections.customer_id', 'connections.pppoe_username', 'connections.status', 'connections.billing_type', 'connections.paid_until', 'packages.name as package'])
                ->groupBy('customer_id');
            foreach ($rows as $c) {
                $tags = implode('|', (array) (json_decode((string) $c->tags, true) ?: []));
                $base = [$c->code, $c->name, $c->phone, (string) $c->phone_alt, (string) $c->email, (string) $c->address, (string) $c->area, $c->status, (string) $c->joined_at, $tags];
                $list = $conns[$c->id] ?? collect();
                if ($list->isEmpty()) {
                    yield [...$base, '', '', '', '', '', (string) ($due[$c->id] ?? 0)];

                    continue;
                }
                foreach ($list as $x) {
                    yield [...$base, (string) $x->package, (string) $x->pppoe_username, (string) $x->status, (string) $x->billing_type, (string) $x->paid_until, (string) ($due[$c->id] ?? 0)];
                }
            }
            $last = (int) $rows->last()->id;
        }
    }
}
