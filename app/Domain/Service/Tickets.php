<?php

declare(strict_types=1);

namespace App\Domain\Service;

use App\Domain\Billing\BusinessClock;
use App\Domain\Core\Customers;
use App\Domain\Core\NumberSequences;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use App\Domain\Permissions\PermissionResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use stdClass;

/** The support desk: open with a reason, assign to a technician (own zone first), work, comment, close (docs/17 Phase 5/6). */
final class Tickets
{
    public const CATEGORIES = ['general', 'no_internet', 'slow', 'billing', 'other'];

    public const PRIORITIES = ['low', 'normal', 'high'];

    /** Open tickets at or above this count mark a technician as overloaded (red badge). */
    public const LOAD_WARN = 5;

    /** Old category → default reason when a caller gives none (customer "I paid" tickets, older code). */
    private const DEFAULT_REASON = ['slow' => 'slow', 'billing' => 'billing'];

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly NumberSequences $numbers,
        private readonly BusinessClock $clock,
        private readonly PermissionResolver $resolver,
        private readonly Customers $customers,
    ) {}

    public function create(?int $actorId, int $customerId, string $subject, ?string $body = null, string $category = 'general', string $priority = 'normal', ?int $connectionId = null, string $source = 'staff', ?string $reason = null): int
    {
        if ($actorId !== null) {
            $this->authorizer->ensure($actorId, 'tickets.create');
        }
        $subject = trim($subject);
        if ($subject === '' || mb_strlen($subject) > 160) {
            throw new PermissionException('Give the ticket a short subject.');
        }
        if (! in_array($category, self::CATEGORIES, true) || ! in_array($priority, self::PRIORITIES, true)) {
            throw new PermissionException('Unknown category or priority.');
        }
        $db = DB::connection('tenant');
        $customer = $db->table('customers')->where('id', $customerId)->first() ?? throw new PermissionException('Unknown customer.');
        $reason ??= self::DEFAULT_REASON[$category] ?? 'other';
        if (! $db->table('ticket_reasons')->where('code', $reason)->where('is_active', true)->exists()) {
            throw new PermissionException('Pick a reason from the list.');
        }
        if ($connectionId !== null && ! $db->table('connections')->where('id', $connectionId)->where('customer_id', $customerId)->exists()) {
            throw new PermissionException('That connection does not belong to this customer.');
        }
        $zoneId = $customer->zone_id === null ? null : (int) $customer->zone_id;

        return $db->transaction(function () use ($actorId, $customerId, $subject, $body, $category, $priority, $connectionId, $source, $reason, $zoneId): int {
            $id = (int) DB::connection('tenant')->table('tickets')->insertGetId([
                'ticket_no' => $this->numbers->next('ticket'), 'customer_id' => $customerId, 'connection_id' => $connectionId, 'zone_id' => $zoneId, 'subject' => $subject, 'body' => $body === null ? null : mb_substr($body, 0, 4000),
                'category' => $category, 'reason_code' => $reason, 'priority' => $priority, 'created_by' => $actorId, 'source' => $source, 'created_at' => $this->clock->nowUtc(),
            ]);
            $this->audit->record($actorId, 'ticket.created', 'allowed', 'ticket', $id, meta: ['category' => $category, 'reason' => $reason, 'source' => $source]);

            return $id;
        });
    }

    public function assign(int $actorId, int $ticketId, ?int $userId): void
    {
        $this->authorizer->ensure($actorId, 'tickets.assign');
        if ($userId !== null && ! DB::connection('tenant')->table('users')->where('id', $userId)->where('status', 'active')->exists()) {
            throw new PermissionException('Pick an active staff member.');
        }
        $n = DB::connection('tenant')->table('tickets')->where('id', $ticketId)->where('status', '!=', 'closed')->update([
            'assigned_to' => $userId, 'status' => $userId === null ? 'open' : 'assigned', 'assigned_at' => $userId === null ? null : $this->clock->nowUtc(), 'started_at' => null,
        ]);
        if ($n === 0) {
            throw new PermissionException('Only an open ticket can be assigned.');
        }
        $this->audit->record($actorId, 'ticket.assigned', 'allowed', 'ticket', $ticketId, meta: ['to' => $userId]);
    }

    /** The assigned technician says "I am on it". */
    public function start(int $actorId, int $ticketId): void
    {
        $this->authorizer->ensure($actorId, 'tickets.view', readOnly: true);
        $n = DB::connection('tenant')->table('tickets')->where('id', $ticketId)->where('assigned_to', $actorId)->where('status', 'assigned')
            ->update(['status' => 'working', 'started_at' => $this->clock->nowUtc()]);
        if ($n === 0) {
            throw new PermissionException('Only a ticket assigned to you can be started.');
        }
        $this->audit->record($actorId, 'ticket.started', 'allowed', 'ticket', $ticketId);
    }

    /** True when the user sees and acts on every ticket (support/manager/owner); false = only their own. */
    public function isDispatcher(int $actorId): bool
    {
        return $this->resolver->check($actorId, 'tickets.assign')->allowed();
    }

    public function comment(int $actorId, int $ticketId, string $body): void
    {
        $this->authorizer->ensure($actorId, 'tickets.create');
        if (trim($body) === '') {
            throw new PermissionException('Write something first.');
        }
        DB::connection('tenant')->table('tickets')->where('id', $ticketId)->first() ?? throw new PermissionException('Unknown ticket.');
        $this->ensureMine($actorId, $ticketId);
        DB::connection('tenant')->table('ticket_comments')->insert(['ticket_id' => $ticketId, 'user_id' => $actorId, 'body' => mb_substr($body, 0, 4000), 'created_at' => $this->clock->nowUtc()]);
    }

    public function close(int $actorId, int $ticketId): void
    {
        $this->authorizer->ensure($actorId, 'tickets.close');
        $this->ensureMine($actorId, $ticketId);
        $n = DB::connection('tenant')->table('tickets')->where('id', $ticketId)->where('status', '!=', 'closed')
            ->update(['status' => 'closed', 'closed_at' => $this->clock->nowUtc(), 'closed_by' => $actorId]);
        if ($n === 0) {
            throw new PermissionException('This ticket is already closed.');
        }
        $this->audit->record($actorId, 'ticket.closed', 'allowed', 'ticket', $ticketId);
    }

    /** @return array<int, array<string, mixed>> */
    public function list(int $actorId, string $status = 'open', int $limit = 100, ?int $zoneId = null, ?string $reason = null): array
    {
        $this->authorizer->ensure($actorId, 'tickets.view', readOnly: true);
        $q = DB::connection('tenant')->table('tickets')->join('customers', 'customers.id', '=', 'tickets.customer_id')
            ->leftJoin('zones', 'zones.id', '=', 'tickets.zone_id')->leftJoin('users as tech', 'tech.id', '=', 'tickets.assigned_to')
            ->leftJoin('ticket_reasons', 'ticket_reasons.code', '=', 'tickets.reason_code')->orderByDesc('tickets.id')->limit($limit);
        if ($status === 'open') {
            $q->where('tickets.status', '!=', 'closed');
        } elseif ($status === 'closed') {
            $q->where('tickets.status', 'closed');
        }
        if (! $this->isDispatcher($actorId)) {
            $q->where('tickets.assigned_to', $actorId);
        }
        if ($zoneId !== null) {
            $q->where('tickets.zone_id', $zoneId);
        }
        if ($reason !== null && $reason !== '') {
            $q->where('tickets.reason_code', $reason);
        }

        return $q->get(['tickets.id', 'tickets.ticket_no', 'tickets.subject', 'tickets.category', 'tickets.reason_code', 'ticket_reasons.name as reason', 'tickets.priority', 'tickets.status', 'tickets.source', 'tickets.assigned_to',
            'tickets.created_at', 'tickets.zone_id', 'zones.name as zone', 'tech.name as technician', 'customers.name as customer', 'customers.code as customer_code'])
            ->map(fn (stdClass $r): array => (array) $r)->all();
    }

    /** @return array{ticket: array<string, mixed>, comments: array<int, array<string, mixed>>} */
    public function show(int $actorId, int $ticketId): array
    {
        $this->authorizer->ensure($actorId, 'tickets.view', readOnly: true);
        $db = DB::connection('tenant');
        $t = $db->table('tickets')->leftJoin('zones', 'zones.id', '=', 'tickets.zone_id')->leftJoin('ticket_reasons', 'ticket_reasons.code', '=', 'tickets.reason_code')
            ->leftJoin('users as tech', 'tech.id', '=', 'tickets.assigned_to')->join('customers', 'customers.id', '=', 'tickets.customer_id')
            ->where('tickets.id', $ticketId)->first(['tickets.*', 'zones.name as zone', 'ticket_reasons.name as reason', 'tech.name as technician', 'customers.name as customer', 'customers.code as customer_code', 'customers.address as customer_address'])
            ?? throw new PermissionException('Unknown ticket.');
        $this->ensureMine($actorId, $ticketId);

        return ['ticket' => (array) $t, 'comments' => $db->table('ticket_comments')->where('ticket_id', $ticketId)->orderBy('id')->get()->map(fn (stdClass $c): array => (array) $c)->all()];
    }

    /**
     * QR links for the customer on a ticket: the desk, or the technician it is assigned to.
     *
     * @return array{whatsapp: string, tel: string}
     */
    public function contact(int $actorId, int $ticketId): array
    {
        $this->authorizer->ensure($actorId, 'tickets.view', readOnly: true);
        $this->ensureMine($actorId, $ticketId);
        $customerId = DB::connection('tenant')->table('tickets')->where('id', $ticketId)->value('customer_id') ?? throw new PermissionException('Unknown ticket.');

        return $this->customers->contactLinks($actorId, (int) $customerId, trusted: true);
    }

    /** @return array<int, array{code: string, name: string, is_active: bool}> */
    public function reasons(bool $onlyActive = true): array
    {
        $q = DB::connection('tenant')->table('ticket_reasons')->orderBy('sort')->orderBy('code');
        if ($onlyActive) {
            $q->where('is_active', true);
        }

        return $q->get()->map(fn (stdClass $r): array => ['code' => (string) $r->code, 'name' => (string) $r->name, 'is_active' => (bool) $r->is_active])->all();
    }

    public function addReason(int $actorId, string $name): void
    {
        $this->authorizer->ensure($actorId, 'org.manage');
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 80) {
            throw new PermissionException('Give the reason a short name.');
        }
        $code = 'r'.substr(bin2hex(random_bytes(6)), 0, 10);
        DB::connection('tenant')->table('ticket_reasons')->insert(['code' => $code, 'name' => $name, 'sort' => 60, 'is_active' => true]);
        $this->audit->record($actorId, 'ticket.reason_added', 'allowed', 'ticket_reason', null, meta: ['code' => $code]);
    }

    public function toggleReason(int $actorId, string $code): void
    {
        $this->authorizer->ensure($actorId, 'org.manage');
        if ($code === 'other') {
            throw new PermissionException('"Other" must stay.');
        }
        $n = DB::connection('tenant')->table('ticket_reasons')->where('code', $code)->update(['is_active' => DB::raw('NOT is_active')]);
        if ($n === 0) {
            throw new PermissionException('Unknown reason.');
        }
        $this->audit->record($actorId, 'ticket.reason_toggled', 'allowed', 'ticket_reason', null, meta: ['code' => $code]);
    }

    /**
     * Technicians with their zones and load; the busiest show the red badge.
     *
     * @return array<int, array{id: int, name: string, zones: list<string>, zone_ids: list<int>, open: int, done_today: int, overloaded: bool}>
     */
    public function technicians(int $actorId): array
    {
        $this->authorizer->ensure($actorId, 'tickets.view', readOnly: true);
        $db = DB::connection('tenant');
        $users = $db->table('users')->join('user_roles', 'user_roles.user_id', '=', 'users.id')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('roles.code', 'technician')->where('users.status', 'active')->orderBy('users.name')->get(['users.id', 'users.name']);
        $zones = $db->table('technician_zones')->join('zones', 'zones.id', '=', 'technician_zones.zone_id')->get(['technician_zones.user_id', 'zones.id', 'zones.name'])->groupBy('user_id');
        $open = $db->table('tickets')->where('status', '!=', 'closed')->whereNotNull('assigned_to')->selectRaw('assigned_to, COUNT(*) as n')->groupBy('assigned_to')->pluck('n', 'assigned_to');
        $dayStart = CarbonImmutable::parse($this->clock->today()->format('Y-m-d'), BusinessClock::TIMEZONE)->utc()->format('Y-m-d H:i:s');
        $done = $db->table('tickets')->where('status', 'closed')->where('closed_at', '>=', $dayStart)->selectRaw('closed_by, COUNT(*) as n')->groupBy('closed_by')->pluck('n', 'closed_by');

        return $users->map(function (stdClass $u) use ($zones, $open, $done): array {
            $z = $zones->get($u->id) ?? collect();
            $n = (int) ($open[$u->id] ?? 0);

            return [
                'id' => (int) $u->id, 'name' => (string) $u->name,
                'zones' => array_values(array_map(fn ($v): string => (string) $v, $z->pluck('name')->all())),
                'zone_ids' => array_values(array_map(fn ($v): int => (int) $v, $z->pluck('id')->all())),
                'open' => $n, 'done_today' => (int) ($done[$u->id] ?? 0), 'overloaded' => $n >= self::LOAD_WARN,
            ];
        })->all();
    }

    /** @param  list<int>  $zoneIds */
    public function setTechnicianZones(int $actorId, int $userId, array $zoneIds): void
    {
        $this->authorizer->ensure($actorId, 'tickets.assign');
        $db = DB::connection('tenant');
        $isTech = $db->table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('user_roles.user_id', $userId)->where('roles.code', 'technician')->exists();
        if (! $isTech) {
            throw new PermissionException('That person is not a technician.');
        }
        $zoneIds = array_values(array_unique(array_map('intval', $zoneIds)));
        if ($zoneIds !== [] && $db->table('zones')->whereIn('id', $zoneIds)->count() !== count($zoneIds)) {
            throw new PermissionException('Unknown zone.');
        }
        $db->transaction(function () use ($db, $userId, $zoneIds): void {
            $db->table('technician_zones')->where('user_id', $userId)->delete();
            foreach ($zoneIds as $z) {
                $db->table('technician_zones')->insert(['user_id' => $userId, 'zone_id' => $z]);
            }
        });
        $this->audit->record($actorId, 'technician.zones_set', 'allowed', 'user', $userId, meta: ['zones' => $zoneIds]);
    }

    /** A technician (no assign right) may touch only tickets assigned to them. */
    private function ensureMine(int $actorId, int $ticketId): void
    {
        if ($this->isDispatcher($actorId)) {
            return;
        }
        if (! DB::connection('tenant')->table('tickets')->where('id', $ticketId)->where('assigned_to', $actorId)->exists()) {
            throw new PermissionException('This ticket is not assigned to you.');
        }
    }
}
