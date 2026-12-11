<?php

declare(strict_types=1);

namespace App\Domain\Approvals;

use App\Domain\Billing\Discounts;
use App\Domain\Payments\PaymentService;
use App\Domain\Permissions\AccessDenied;
use App\Domain\Permissions\ApprovalService;
use App\Domain\Permissions\Decision;
use App\Domain\Permissions\Outcome;
use App\Domain\Permissions\PermissionException;
use App\Domain\Permissions\PermissionResolver;
use App\Domain\Service\ServiceActions;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;
use stdClass;

/**
 * Maker-checker for real actions (docs/13 §৬). An action within the person's limit is done at once; above it a request
 * is written down, and it is carried out the moment someone with a high enough limit approves it, in their name.
 * A new kind of approvable action needs an entry here: how to ask, how to run it and how to describe it.
 */
final class ApprovalDesk
{
    public const REFUND = 'payment.refund';

    public const PROMISE = 'service.promise';

    public const DISCOUNT = 'discount.grant';

    public function __construct(
        private readonly ApprovalService $approvals,
        private readonly PermissionResolver $resolver,
        private readonly PaymentService $payments,
        private readonly ServiceActions $service,
        private readonly Discounts $discounts,
        private readonly ClockInterface $clock,
    ) {}

    /** @return bool true when it was sent for approval instead of being done */
    public function refund(int $actorId, int $paymentId, int $amountMinor, string $reason, int $moneyAccountId): bool
    {
        try {
            $this->payments->refund($actorId, $paymentId, $amountMinor, $reason, $moneyAccountId);

            return false;
        } catch (AccessDenied $e) {
            $this->mustBeOverLimit($e);
        }
        $this->payments->assertRefundable($paymentId, $amountMinor, $moneyAccountId);
        $this->approvals->request($actorId, self::REFUND, 'payments.refund',
            ['payment_id' => $paymentId, 'amount_minor' => $amountMinor, 'reason' => $reason, 'money_account_id' => $moneyAccountId],
            $amountMinor, 'payment', $paymentId, $reason);

        return true;
    }

    /** @return bool true when it was sent for approval instead of being done */
    public function promise(int $actorId, int $connectionId, string $until, ?string $note): bool
    {
        try {
            $this->service->promise($actorId, $connectionId, $until, $note);

            return false;
        } catch (AccessDenied $e) {
            $this->mustBeOverLimit($e);
        }
        $days = $this->service->assertPromisable($actorId, $connectionId, $until)['days'];
        // the "amount" a promise is judged by is its length in days
        $this->approvals->request($actorId, self::PROMISE, 'service.promise',
            ['connection_id' => $connectionId, 'until' => $until, 'note' => $note], $days, 'connection', $connectionId, $note);

        return true;
    }

    /**
     * A discount within the person's percentage limit is given at once; above it, it waits for someone whose limit covers it.
     *
     * @return bool true when it was sent for approval instead of being done
     */
    public function discount(int $actorId, int $customerId, string $type, int $value, string $validFrom, ?string $validTo, string $reason, ?int $connectionId = null): bool
    {
        try {
            $this->discounts->grant($actorId, $customerId, $type, $value, $validFrom, $validTo, $reason, $connectionId);

            return false;
        } catch (AccessDenied $e) {
            $this->mustBeOverLimit($e);
        }
        $percent = $this->discounts->assertGrantable($customerId, $type, $value, $validFrom, $validTo, $reason, $connectionId);
        // the "amount" a discount is judged by is its size in whole percent of the price
        $this->approvals->request($actorId, self::DISCOUNT, 'discounts.apply',
            ['customer_id' => $customerId, 'type' => $type, 'value' => $value, 'valid_from' => $validFrom, 'valid_to' => $validTo, 'reason' => $reason, 'connection_id' => $connectionId],
            $percent, 'customer', $customerId, $reason);

        return true;
    }

    /** Approves and carries out in one transaction: if the action can no longer be done, the request stays pending. */
    public function approve(int $approverId, string $approvalId, string $note): void
    {
        $request = $this->find($approvalId);
        $amount = $request->amount_minor === null ? null : (int) $request->amount_minor;
        // ask for the password first, so the screen can prompt for it
        if ($this->resolver->check($approverId, (string) $request->permission, null, $amount)->outcome === Outcome::NeedsStepUp) {
            throw new AccessDenied((string) $request->permission, new Decision(Outcome::NeedsStepUp, 'step_up_required'));
        }

        DB::connection('tenant')->transaction(function () use ($approverId, $approvalId, $note): void {
            $this->approvals->approve($approverId, $approvalId, $note);
            $request = $this->find($approvalId);
            if ($request->status !== 'approved') {
                return; // still waiting for a second approver
            }
            /** @var array<string, mixed> $payload */
            $payload = json_decode((string) $request->payload, true, 512, JSON_THROW_ON_ERROR);
            $this->approvals->consume($approvalId, $payload);
            $this->run($approverId, (string) $request->action_type, $payload);
        });
    }

    public function reject(int $approverId, string $approvalId, string $note): void
    {
        $request = $this->find($approvalId);
        if (! $this->mayDecide($approverId, $request)) {
            throw new PermissionException('Not eligible to decide on this request.');
        }
        $this->approvals->reject($approverId, $approvalId, $note);
    }

    public function cancel(int $requesterId, string $approvalId): void
    {
        $this->approvals->cancel($requesterId, $approvalId);
    }

    /**
     * What this person may see: requests waiting for a decision they can give, and their own requests and decisions.
     * Whoever reads the audit log sees all of the history.
     *
     * @return array{waiting: list<array<string, mixed>>, history: list<array<string, mixed>>}
     */
    public function listFor(int $actorId): array
    {
        $db = DB::connection('tenant');
        $seesAll = $this->resolver->check($actorId, 'audit.view', readOnly: true)->allowed();
        $decided = $db->table('approval_decisions')->where('user_id', $actorId)->pluck('approval_id')->all();
        $names = $db->table('users')->pluck('name', 'id');
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');

        $open = $db->table('approval_requests')->where('status', 'pending')->where('expires_at', '>=', $now)->orderBy('created_at')->get();
        $waiting = [];
        foreach ($open as $r) {
            $mine = (int) $r->requester_id === $actorId;
            $canDecide = ! $mine && $this->mayDecide($actorId, $r);
            if ($mine || $canDecide) {
                $waiting[] = $this->describe($r, $names->all()) + ['mine' => $mine, 'can_decide' => $canDecide];
            }
        }

        $history = [];
        $closed = $db->table('approval_requests')
            ->where(fn ($q) => $q->where('status', '!=', 'pending')->orWhere('expires_at', '<', $now))
            ->when(! $seesAll, fn ($q) => $q->where(fn ($w) => $w->where('requester_id', $actorId)->orWhereIn('id', $decided)))
            ->orderByDesc('created_at')->limit(50)->get();
        $decisions = $db->table('approval_decisions')->whereIn('approval_id', $closed->pluck('id'))->orderBy('id')->get()->groupBy('approval_id');
        foreach ($closed as $r) {
            $last = $decisions->get($r->id)?->last();
            $history[] = $this->describe($r, $names->all()) + [
                'status' => $r->status === 'pending' ? 'expired' : (string) $r->status,
                'decided_by' => $last === null ? null : (string) ($names[$last->user_id] ?? '?'),
                'decision_note' => $last === null ? null : (string) $last->reason,
            ];
        }

        return ['waiting' => $waiting, 'history' => $history];
    }

    private function mayDecide(int $userId, stdClass $request): bool
    {
        $outcome = $this->resolver->check($userId, (string) $request->permission, null, $request->amount_minor === null ? null : (int) $request->amount_minor)->outcome;

        return $outcome === Outcome::Allow || $outcome === Outcome::NeedsStepUp;
    }

    /** @param array<string, mixed> $p */
    private function run(int $actorId, string $actionType, array $p): void
    {
        match ($actionType) {
            self::REFUND => $this->payments->refund($actorId, (int) $p['payment_id'], (int) $p['amount_minor'], (string) $p['reason'], (int) $p['money_account_id']),
            self::PROMISE => $this->service->promise($actorId, (int) $p['connection_id'], (string) $p['until'], $p['note'] === null ? null : (string) $p['note']),
            self::DISCOUNT => $this->discounts->grant($actorId, (int) $p['customer_id'], (string) $p['type'], (int) $p['value'], (string) $p['valid_from'], $p['valid_to'] === null ? null : (string) $p['valid_to'], (string) $p['reason'], $p['connection_id'] === null ? null : (int) $p['connection_id']),
            default => throw new PermissionException('This kind of request cannot be carried out here.'),
        };
    }

    private function find(string $approvalId): stdClass
    {
        return DB::connection('tenant')->table('approval_requests')->where('id', $approvalId)->first()
            ?? throw new PermissionException('Unknown approval request.');
    }

    /**
     * @param  array<array-key, mixed>  $names
     * @return array<string, mixed>
     */
    private function describe(stdClass $r, array $names): array
    {
        $db = DB::connection('tenant');
        /** @var array<string, mixed> $p */
        $p = json_decode((string) $r->payload, true, 512, JSON_THROW_ON_ERROR);
        $out = [
            'id' => (string) $r->id, 'type' => (string) $r->action_type, 'requester' => (string) ($names[$r->requester_id] ?? '?'),
            'reason' => $r->reason === null ? null : (string) $r->reason, 'asked_at' => (string) $r->created_at, 'expires_at' => (string) $r->expires_at,
            'customer' => null, 'reference' => null, 'amount_minor' => null, 'until' => null, 'days' => null,
        ];
        if ($r->action_type === self::REFUND) {
            $row = $db->table('payments')->join('customers', 'customers.id', '=', 'payments.customer_id')->where('payments.id', $p['payment_id'])
                ->first(['payments.receipt_no', 'customers.code', 'customers.name']);
            $out['amount_minor'] = (int) $p['amount_minor'];
            $out['reference'] = $row?->receipt_no;
        } elseif ($r->action_type === self::DISCOUNT) {
            $row = $db->table('customers')->where('id', $p['customer_id'] ?? 0)->first(['code', 'name']);
            $out['reference'] = ($p['type'] ?? '') === 'percent' ? rtrim(rtrim(number_format(((int) ($p['value'] ?? 0)) / 100, 2, '.', ''), '0'), '.').'%' : '৳'.number_format(((int) ($p['value'] ?? 0)) / 100, 2);
        } else {
            $row = $db->table('connections')->join('customers', 'customers.id', '=', 'connections.customer_id')->where('connections.id', $p['connection_id'] ?? 0)
                ->first(['connections.pppoe_username', 'customers.code', 'customers.name']);
            $out['until'] = $p['until'] ?? null;
            $out['days'] = $r->amount_minor === null ? null : (int) $r->amount_minor;
            $out['reference'] = $row?->pppoe_username;
        }
        $out['customer'] = $row === null ? null : "{$row->name} ({$row->code})";

        return $out;
    }

    private function mustBeOverLimit(AccessDenied $e): void
    {
        if ($e->decision->outcome !== Outcome::NeedsApproval) {
            throw $e;
        }
    }
}
