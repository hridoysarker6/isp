<?php

declare(strict_types=1);

namespace App\Domain\Service;

use App\Domain\Billing\BusinessClock;
use App\Domain\Core\NumberSequences;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use Illuminate\Support\Facades\DB;
use stdClass;

/** The smallest useful support desk: open, assign, comment, close (docs/17 Phase 5). */
final class Tickets
{
    public const CATEGORIES = ['general', 'no_internet', 'slow', 'billing', 'other'];

    public const PRIORITIES = ['low', 'normal', 'high'];

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly NumberSequences $numbers,
        private readonly BusinessClock $clock,
    ) {}

    public function create(?int $actorId, int $customerId, string $subject, ?string $body = null, string $category = 'general', string $priority = 'normal', ?int $connectionId = null, string $source = 'staff'): int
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
        $db->table('customers')->where('id', $customerId)->first() ?? throw new PermissionException('Unknown customer.');
        if ($connectionId !== null && ! $db->table('connections')->where('id', $connectionId)->where('customer_id', $customerId)->exists()) {
            throw new PermissionException('That connection does not belong to this customer.');
        }

        return $db->transaction(function () use ($actorId, $customerId, $subject, $body, $category, $priority, $connectionId, $source): int {
            $id = (int) DB::connection('tenant')->table('tickets')->insertGetId([
                'ticket_no' => $this->numbers->next('ticket'), 'customer_id' => $customerId, 'connection_id' => $connectionId, 'subject' => $subject, 'body' => $body === null ? null : mb_substr($body, 0, 4000),
                'category' => $category, 'priority' => $priority, 'created_by' => $actorId, 'source' => $source, 'created_at' => $this->clock->nowUtc(),
            ]);
            $this->audit->record($actorId, 'ticket.created', 'allowed', 'ticket', $id, meta: ['category' => $category, 'source' => $source]);

            return $id;
        });
    }

    public function assign(int $actorId, int $ticketId, ?int $userId): void
    {
        $this->authorizer->ensure($actorId, 'tickets.assign');
        $n = DB::connection('tenant')->table('tickets')->where('id', $ticketId)->where('status', '!=', 'closed')
            ->update(['assigned_to' => $userId, 'status' => $userId === null ? 'open' : 'assigned']);
        if ($n === 0) {
            throw new PermissionException('Only an open ticket can be assigned.');
        }
        $this->audit->record($actorId, 'ticket.assigned', 'allowed', 'ticket', $ticketId, meta: ['to' => $userId]);
    }

    public function comment(int $actorId, int $ticketId, string $body): void
    {
        $this->authorizer->ensure($actorId, 'tickets.create');
        if (trim($body) === '') {
            throw new PermissionException('Write something first.');
        }
        DB::connection('tenant')->table('tickets')->where('id', $ticketId)->first() ?? throw new PermissionException('Unknown ticket.');
        DB::connection('tenant')->table('ticket_comments')->insert(['ticket_id' => $ticketId, 'user_id' => $actorId, 'body' => mb_substr($body, 0, 4000), 'created_at' => $this->clock->nowUtc()]);
    }

    public function close(int $actorId, int $ticketId): void
    {
        $this->authorizer->ensure($actorId, 'tickets.close');
        $n = DB::connection('tenant')->table('tickets')->where('id', $ticketId)->where('status', '!=', 'closed')
            ->update(['status' => 'closed', 'closed_at' => $this->clock->nowUtc(), 'closed_by' => $actorId]);
        if ($n === 0) {
            throw new PermissionException('This ticket is already closed.');
        }
        $this->audit->record($actorId, 'ticket.closed', 'allowed', 'ticket', $ticketId);
    }

    /** @return array<int, array<string, mixed>> */
    public function list(int $actorId, string $status = 'open', int $limit = 100): array
    {
        $this->authorizer->ensure($actorId, 'tickets.view', readOnly: true);
        $q = DB::connection('tenant')->table('tickets')->join('customers', 'customers.id', '=', 'tickets.customer_id')->orderByDesc('tickets.id')->limit($limit);
        if ($status === 'open') {
            $q->where('tickets.status', '!=', 'closed');
        } elseif ($status === 'closed') {
            $q->where('tickets.status', 'closed');
        }

        return $q->get(['tickets.id', 'tickets.ticket_no', 'tickets.subject', 'tickets.category', 'tickets.priority', 'tickets.status', 'tickets.source', 'tickets.assigned_to', 'tickets.created_at', 'customers.name as customer', 'customers.code as customer_code'])
            ->map(fn (stdClass $r): array => (array) $r)->all();
    }

    /** @return array{ticket: array<string, mixed>, comments: array<int, array<string, mixed>>} */
    public function show(int $actorId, int $ticketId): array
    {
        $this->authorizer->ensure($actorId, 'tickets.view', readOnly: true);
        $db = DB::connection('tenant');
        $t = $db->table('tickets')->where('id', $ticketId)->first() ?? throw new PermissionException('Unknown ticket.');

        return ['ticket' => (array) $t, 'comments' => $db->table('ticket_comments')->where('ticket_id', $ticketId)->orderBy('id')->get()->map(fn (stdClass $c): array => (array) $c)->all()];
    }
}
