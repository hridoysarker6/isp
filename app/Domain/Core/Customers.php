<?php

declare(strict_types=1);

namespace App\Domain\Core;

use App\Domain\Encryption\TenantCipher;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\FieldMask;
use App\Domain\Permissions\PermissionException;
use App\Domain\Permissions\PermissionResolver;
use App\Domain\Permissions\ScopedQuery;
use App\Domain\Settings\SettingsResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Psr\Clock\ClockInterface;

/** Customers and their connections: create, search, change status. Every call checks permission and writes the audit log. */
final class Customers
{
    public const STATUSES = ['new', 'active', 'left', 'blocked'];

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly ScopedQuery $scoped,
        private readonly NumberSequences $numbers,
        private readonly SettingsResolver $settings,
        private readonly TenantCipher $cipher,
        private readonly ClockInterface $clock,
        private readonly FieldMask $mask,
        private readonly PermissionResolver $resolver,
    ) {}

    /**
     * @param  array<string, mixed>  $data  name and phone are required; the rest are optional columns
     * @return array{id: int, code: string}
     */
    public function create(int $actorId, array $data): array
    {
        $this->authorizer->ensure($actorId, 'customers.create');

        return $this->insertCustomer($actorId, $data, null);
    }

    /**
     * A customer a reseller's own login signs up: the same checks and the same rows, but no staff permission (the portal has already
     * checked the reseller may do this) and the customer is the reseller's from the first moment.
     *
     * @param  array<string, mixed>  $data
     * @return array{id: int, code: string}
     */
    public function createForReseller(int $actorId, int $resellerId, array $data): array
    {
        return $this->insertCustomer($actorId, $data, $resellerId);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{id: int, code: string}
     */
    private function insertCustomer(int $actorId, array $data, ?int $resellerId): array
    {
        $data += ['name' => '', 'phone' => ''];
        if (trim((string) $data['name']) === '') {
            throw new PermissionException('Name is required.');
        }
        $phone = PhoneNumber::normalize((string) $data['phone']) ?? throw new PermissionException('Phone must be a Bangladesh mobile number (01XXXXXXXXX).');
        $alt = isset($data['phone_alt']) && $data['phone_alt'] !== '' ? (PhoneNumber::normalize((string) $data['phone_alt']) ?? throw new PermissionException('Second phone is not a valid mobile number.')) : null;
        $type = $data['customer_type'] ?? 'individual';
        if (! in_array($type, ['individual', 'corporate'], true)) {
            throw new PermissionException('Customer type must be individual or corporate.');
        }
        $this->assertPlacement($data['branch_id'] ?? null, $data['zone_id'] ?? null, $data['pop_id'] ?? null);

        return DB::connection('tenant')->transaction(function () use ($actorId, $data, $phone, $alt, $type, $resellerId): array {
            $now = $this->now();
            $code = $this->numbers->next('customer');
            $id = (int) DB::connection('tenant')->table('customers')->insertGetId([
                'uuid' => (string) Str::uuid(), 'code' => $code, 'name' => $data['name'], 'father_name' => $data['father_name'] ?? null,
                'phone' => $phone, 'phone_alt' => $alt, 'email' => $data['email'] ?? null,
                'nid_no_encrypted' => ($data['nid_no'] ?? '') === '' ? null : $this->cipher->encrypt((string) $data['nid_no']),
                'customer_type' => $type, 'vat_bin' => $data['vat_bin'] ?? null,
                'address' => $data['address'] ?? null, 'area' => $data['area'] ?? null,
                'branch_id' => $data['branch_id'] ?? null, 'zone_id' => $data['zone_id'] ?? null, 'pop_id' => $data['pop_id'] ?? null,
                'billing_mode' => (string) $this->settings->get('billing.mode'), 'status' => 'new', 'joined_at' => substr($now, 0, 10), 'reseller_id' => $resellerId,
                'tags' => json_encode($data['tags'] ?? []), 'notes' => $data['notes'] ?? null,
                'created_by' => $actorId, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->history($id, null, 'new', null, $actorId);
            $this->audit->record($actorId, 'customer.created', 'allowed', 'customer', $id, meta: ['code' => $code]);

            return ['id' => $id, 'code' => $code];
        });
    }

    /**
     * Adds a connection. Billing type/cycle are copied from today's settings and stay on the row (the column is the truth).
     *
     * @return array{id: int}
     */
    public function addConnection(int $actorId, int $customerId, int $packageId, ?string $pppoeUsername = null, ?string $pppoePassword = null, ?int $popId = null, int $installationFeeMinor = 0): array
    {
        $this->authorizer->ensure($actorId, 'connections.create');

        return $this->insertConnection($actorId, $customerId, $packageId, $pppoeUsername, $pppoePassword, $popId, $installationFeeMinor);
    }

    /**
     * A line a reseller signs up for its own customer. It always starts "pending" and is a recharge line, because the reseller's wallet
     * pays by recharge; the ISP switches it on after the install.
     *
     * @return array{id: int}
     */
    public function addConnectionForReseller(int $actorId, int $customerId, int $packageId, string $pppoeUsername, string $pppoePassword): array
    {
        return $this->insertConnection($actorId, $customerId, $packageId, $pppoeUsername, $pppoePassword, null, 0, 'recharge');
    }

    /** @return array{id: int} */
    private function insertConnection(int $actorId, int $customerId, int $packageId, ?string $pppoeUsername, ?string $pppoePassword, ?int $popId, int $installationFeeMinor, ?string $forceBillingType = null): array
    {
        $customer = DB::connection('tenant')->table('customers')->where('id', $customerId)->first() ?? throw new PermissionException('Unknown customer.');
        $package = DB::connection('tenant')->table('packages')->where('id', $packageId)->where('is_active', true)->whereNull('deleted_at')->first()
            ?? throw new PermissionException('Unknown or inactive package.');
        $username = $pppoeUsername === null ? null : mb_strtolower(trim($pppoeUsername));
        if ($username === '') {
            $username = null;
        }
        if ($username !== null && DB::connection('tenant')->table('connections')->where('pppoe_username', $username)->exists()) {
            throw new PermissionException("PPPoE username {$username} is already in use.");
        }
        if ($package->type === 'pppoe' && $username === null) {
            throw new PermissionException('A PPPoE package needs a PPPoE username.');
        }

        return DB::connection('tenant')->transaction(function () use ($actorId, $customer, $package, $username, $pppoePassword, $popId, $installationFeeMinor, $forceBillingType): array {
            $now = $this->now();
            $id = (int) DB::connection('tenant')->table('connections')->insertGetId([
                'uuid' => (string) Str::uuid(), 'customer_id' => $customer->id, 'type' => $package->type, 'package_id' => $package->id,
                'pop_id' => $popId ?? $customer->pop_id, 'pppoe_username' => $username,
                'pppoe_password_encrypted' => $pppoePassword === null || $pppoePassword === '' ? null : $this->cipher->encrypt($pppoePassword),
                'billing_type' => $forceBillingType ?? $package->billing_type_default ?? (string) $this->settings->get('billing.type'),
                'billing_cycle' => (string) $this->settings->get('billing.cycle'),
                'billing_day' => (int) $this->settings->get('billing.cycle_day'),
                'status' => 'pending', 'installation_fee_minor' => $installationFeeMinor, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->audit->record($actorId, 'connection.created', 'allowed', 'connection', $id, meta: ['customer_id' => (int) $customer->id, 'package' => $package->code]);

            return ['id' => $id];
        });
    }

    public function setStatus(int $actorId, int $customerId, string $status, ?string $reason = null): void
    {
        $this->authorizer->ensure($actorId, 'customers.edit');
        if (! in_array($status, self::STATUSES, true)) {
            throw new PermissionException("Unknown customer status {$status}.");
        }
        DB::connection('tenant')->transaction(function () use ($actorId, $customerId, $status, $reason): void {
            $row = DB::connection('tenant')->table('customers')->where('id', $customerId)->lockForUpdate()->first() ?? throw new PermissionException('Unknown customer.');
            if ($row->status === $status) {
                return;
            }
            $now = $this->now();
            DB::connection('tenant')->table('customers')->where('id', $customerId)->update([
                'status' => $status, 'left_at' => $status === 'left' ? substr($now, 0, 10) : null, 'updated_at' => $now,
            ]);
            $this->history($customerId, (string) $row->status, $status, $reason, $actorId);
            $this->audit->record($actorId, 'customer.status_changed', 'allowed', 'customer', $customerId, meta: ['from' => $row->status, 'to' => $status]);
        });
    }

    /**
     * One search box: name, phone, customer code or PPPoE username. The caller's scopes (branch, zone…) are applied.
     *
     * @return array{data: array<int, array<string, mixed>>, next_cursor: ?int}
     */
    public function search(int $actorId, ?string $term = null, ?string $status = null, int $limit = 25, ?int $afterId = null, ?int $zoneId = null, ?int $packageId = null, ?string $card = null): array
    {
        $this->authorizer->ensure($actorId, 'customers.view', readOnly: true);
        $q = DB::connection('tenant')->table('customers');
        $this->scoped->apply($q, $actorId, 'customers.view');
        if ($zoneId !== null) {
            $q->where('zone_id', $zoneId);
        }
        if ($packageId !== null) {
            $q->whereIn('id', DB::connection('tenant')->table('connections')->select('customer_id')->where('package_id', $packageId));
        }
        if ($card !== null && $card !== '') {
            $this->applyCard($q, $card);
        }
        if ($status !== null && $status !== '') {
            $q->where('status', $status);
        }
        $term = trim((string) $term);
        if ($term !== '') {
            $phone = PhoneNumber::normalize($term);
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';
            $q->where(function ($w) use ($term, $phone, $like): void {
                $w->where('code', $term)->orWhere('name', 'like', $like)
                    ->orWhereIn('id', DB::connection('tenant')->table('connections')->select('customer_id')->where('pppoe_username', mb_strtolower($term)));
                if ($phone !== null) {
                    $w->orWhere('phone', $phone)->orWhere('phone_alt', $phone);
                } elseif (ctype_digit($term)) {
                    $w->orWhere('phone', 'like', $term.'%');
                }
            });
        }
        if ($afterId !== null) {
            $q->where('id', '<', $afterId);
        }
        $limit = max(1, min(100, $limit));
        $rows = $q->orderByDesc('id')->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);

        $masked = $this->phoneMaskedFor($actorId);
        $extra = $this->listExtras(array_values(array_map(intval(...), $rows->pluck('id')->all())));

        return [
            'data' => $rows->map(fn ($c): array => [
                'id' => (int) $c->id, 'code' => $c->code, 'name' => $c->name,
                'phone' => $masked ? FieldMask::phone((string) $c->phone) : (string) $c->phone, 'phone_masked' => $masked,
                'area' => $c->area, 'status' => $c->status, 'joined_at' => $c->joined_at,
            ] + ($extra[(int) $c->id] ?? ['connection' => null, 'connections' => 0, 'owed_minor' => 0, 'wallet_minor' => 0]))->values()->all(),
            'next_cursor' => $more && $rows->last() !== null ? (int) $rows->last()->id : null,
        ];
    }

    public const CARDS = ['active', 'new', 'left', 'blocked', 'expired', 'expire_today', 'expire_3', 'expire_7', 'suspended', 'new_month'];

    /**
     * The numbers on the cards above the customer list. Each one is exactly what the same card shows when clicked (same filter, same scope).
     *
     * @return array<string, int>
     */
    public function summary(int $actorId): array
    {
        $this->authorizer->ensure($actorId, 'customers.view', readOnly: true);
        $count = function (?string $card) use ($actorId): int {
            $q = DB::connection('tenant')->table('customers');
            $this->scoped->apply($q, $actorId, 'customers.view');
            if ($card !== null) {
                $this->applyCard($q, $card);
            }

            return $q->count();
        };
        $out = ['total' => $count(null)];
        foreach (self::CARDS as $card) {
            $out[$card] = $count($card);
        }

        return $out;
    }

    /**
     * Whether this person sees phone numbers part-hidden in lists (`ui.mask_phone_for_roles`, docs/13 §৫). Someone with any role
     * in that list gets the masked form; everyone else sees the full number so they can call or message straight from the list.
     */
    public function phoneMaskedFor(int $actorId): bool
    {
        $roles = $this->settings->get('ui.mask_phone_for_roles');
        $roles = is_array($roles) ? array_filter($roles, is_string(...)) : [];

        return array_intersect($this->resolver->roleCodes($actorId), $roles) !== [];
    }

    /**
     * What the list needs to act on a customer without opening them: the main line (first one not terminated), how many
     * lines, what they owe and hold in the wallet. Three queries for the whole page, not three per row.
     *
     * @param  list<int>  $ids
     * @return array<int, array{connection: array{id: int, pppoe_username: ?string, package: string, package_id: int, status: string, service_level: string, expires_on: ?string, billing_type: string, blocked: bool, promise_until: ?string}|null, connections: int, owed_minor: int, wallet_minor: int}>
     */
    private function listExtras(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $db = DB::connection('tenant');
        $lines = $db->table('connections')->join('packages', 'packages.id', '=', 'connections.package_id')->whereIn('connections.customer_id', $ids)
            ->orderByRaw("connections.status = 'terminated'")->orderBy('connections.id')
            ->get(['connections.id', 'connections.customer_id', 'connections.pppoe_username', 'packages.name as package', 'connections.package_id', 'connections.status',
                'connections.service_level', 'connections.expires_on', 'connections.billing_type']);
        $lineIds = $lines->pluck('id')->all();
        $blocked = $lineIds === [] ? [] : $db->table('connection_holds')->whereIn('connection_id', $lineIds)->whereNull('cleared_at')->where('reason_code', 'manual_admin')
            ->pluck('connection_id')->map(fn ($id): int => (int) $id)->all();
        $promises = $lineIds === [] ? collect() : $db->table('promises')->whereIn('connection_id', $lineIds)->where('status', 'active')->pluck('promised_until', 'connection_id');
        $balances = $db->table('party_balances')->join('ledger_accounts', 'ledger_accounts.id', '=', 'party_balances.account_id')
            ->whereIn('ledger_accounts.code', ['AR_CUSTOMER', 'CUSTOMER_WALLET'])->where('party_balances.party_type', 'customer')->whereIn('party_balances.party_id', $ids)
            ->get(['ledger_accounts.code', 'party_balances.party_id', 'party_balances.balance_minor']);

        $out = [];
        foreach ($ids as $id) {
            $mine = $lines->where('customer_id', $id);
            $main = $mine->first();
            $out[$id] = [
                'connection' => $main === null ? null : [
                    'id' => (int) $main->id, 'pppoe_username' => $main->pppoe_username, 'package' => (string) $main->package, 'package_id' => (int) $main->package_id,
                    'status' => (string) $main->status, 'service_level' => (string) $main->service_level, 'expires_on' => $main->expires_on,
                    'billing_type' => (string) $main->billing_type, 'blocked' => in_array((int) $main->id, $blocked, true),
                    'promise_until' => isset($promises[$main->id]) ? (string) $promises[$main->id] : null,
                ],
                'connections' => $mine->count(),
                'owed_minor' => (int) $balances->where('party_id', $id)->where('code', 'AR_CUSTOMER')->sum('balance_minor'),
                'wallet_minor' => (int) $balances->where('party_id', $id)->where('code', 'CUSTOMER_WALLET')->sum('balance_minor'),
            ];
        }

        return $out;
    }

    /** @param  Builder  $q */
    private function applyCard($q, string $card): void
    {
        if (! in_array($card, self::CARDS, true)) {
            throw new PermissionException('Unknown filter.');
        }
        $today = CarbonImmutable::instance($this->clock->now())->setTimezone('Asia/Dhaka')->startOfDay();
        $live = fn () => DB::connection('tenant')->table('connections')->select('customer_id')->where('status', 'active');
        match ($card) {
            'active', 'new', 'left', 'blocked' => $q->where('status', $card),
            'new_month' => $q->where('joined_at', '>=', $today->startOfMonth()->format('Y-m-d')),
            'expired' => $q->whereIn('id', $live()->where('expires_on', '<', $today->format('Y-m-d'))),
            'expire_today' => $q->whereIn('id', $live()->where('expires_on', $today->format('Y-m-d'))),
            'expire_3' => $q->whereIn('id', $live()->whereBetween('expires_on', [$today->format('Y-m-d'), $today->addDays(3)->format('Y-m-d')])),
            'expire_7' => $q->whereIn('id', $live()->whereBetween('expires_on', [$today->format('Y-m-d'), $today->addDays(7)->format('Y-m-d')])),
            'suspended' => $q->whereIn('id', $live()->where('service_level', '!=', 'normal')),
        };
    }

    /**
     * The links a phone camera opens from the QR code: WhatsApp chat and a call. The full number is shown only to someone
     * who may reveal it, and every reveal is written to the data-access log. `$trusted` skips the customer scope for a caller
     * that has already proven the person may work on this customer (a technician's own ticket).
     *
     * @return array{whatsapp: string, tel: string}
     */
    public function contactLinks(int $actorId, int $customerId, bool $trusted = false): array
    {
        $this->authorizer->ensure($actorId, 'customers.secret.reveal');
        $q = DB::connection('tenant')->table('customers')->where('id', $customerId);
        if (! $trusted) {
            $this->scoped->apply($q, $actorId, 'customers.view');
        }
        $c = $q->first() ?? throw new PermissionException('Customer not found.');
        $phone = PhoneNumber::normalize((string) $c->phone) ?? throw new PermissionException('This customer has no valid mobile number.');
        $this->mask->reveal($actorId, 'customers.secret.reveal', 'customer', $customerId, 'phone', $phone, 'Contact QR code');

        return ['whatsapp' => 'https://wa.me/88'.$phone, 'tel' => 'tel:+88'.$phone];
    }

    /** @return array<string, mixed> */
    public function show(int $actorId, int $customerId): array
    {
        $this->authorizer->ensure($actorId, 'customers.view', readOnly: true);
        $q = DB::connection('tenant')->table('customers')->where('id', $customerId);
        $c = $this->scoped->apply($q, $actorId, 'customers.view')->first() ?? throw new PermissionException('Customer not found.');
        $connections = DB::connection('tenant')->table('connections')->join('packages', 'packages.id', '=', 'connections.package_id')
            ->where('connections.customer_id', $customerId)
            ->get(['connections.id', 'connections.type', 'connections.pppoe_username', 'connections.status', 'connections.service_level', 'connections.billing_type', 'packages.name as package', 'packages.price_minor']);
        $history = DB::connection('tenant')->table('customer_status_history')->where('customer_id', $customerId)->orderByDesc('id')->limit(20)->get(['from_status', 'to_status', 'reason', 'created_at']);

        return [
            'id' => (int) $c->id, 'code' => $c->code, 'name' => $c->name, 'father_name' => $c->father_name,
            'phone' => FieldMask::phone((string) $c->phone), 'phone_alt' => $c->phone_alt === null ? null : FieldMask::phone((string) $c->phone_alt),
            'email' => $c->email, 'address' => $c->address, 'area' => $c->area, 'customer_type' => $c->customer_type,
            'status' => $c->status, 'joined_at' => $c->joined_at, 'billing_mode' => $c->billing_mode, 'notes' => $c->notes,
            'tags' => json_decode((string) $c->tags, true) ?: [],
            'connections' => $connections->map(fn ($x): array => [
                'id' => (int) $x->id, 'type' => $x->type, 'pppoe_username' => $x->pppoe_username, 'status' => $x->status,
                'service_level' => $x->service_level, 'billing_type' => $x->billing_type, 'package' => $x->package, 'price_minor' => (int) $x->price_minor,
            ])->values()->all(),
            'history' => $history->map(fn ($h): array => (array) $h)->values()->all(),
        ];
    }

    private function assertPlacement(?int $branchId, ?int $zoneId, ?int $popId): void
    {
        $db = DB::connection('tenant');
        if ($zoneId !== null && ($branchId === null || ! $db->table('zones')->where('id', $zoneId)->where('branch_id', $branchId)->exists())) {
            throw new PermissionException('That zone does not belong to the chosen branch.');
        }
        if ($popId !== null && ($zoneId === null || ! $db->table('pops')->where('id', $popId)->where('zone_id', $zoneId)->exists())) {
            throw new PermissionException('That POP does not belong to the chosen zone.');
        }
        if ($branchId !== null && ! $db->table('branches')->where('id', $branchId)->exists()) {
            throw new PermissionException('Unknown branch.');
        }
    }

    private function history(int $customerId, ?string $from, string $to, ?string $reason, int $by): void
    {
        DB::connection('tenant')->table('customer_status_history')->insert([
            'customer_id' => $customerId, 'from_status' => $from, 'to_status' => $to, 'reason' => $reason, 'by_user' => $by, 'created_at' => $this->now(),
        ]);
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
