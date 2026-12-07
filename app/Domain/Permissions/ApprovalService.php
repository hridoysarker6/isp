<?php

declare(strict_types=1);

namespace App\Domain\Permissions;

use App\Domain\Settings\SettingsResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Psr\Clock\ClockInterface;
use stdClass;

/**
 * Maker-checker (docs/13 §৬). The payload is frozen by hash; the approved request is
 * consumed exactly once by the service that performs the action.
 */
final class ApprovalService
{
    public function __construct(
        private readonly PermissionResolver $resolver,
        private readonly StepUp $stepUp,
        private readonly AuditLogger $audit,
        private readonly SettingsResolver $settings,
        private readonly ClockInterface $clock,
    ) {}

    /** @param array<string, mixed> $payload */
    public function request(int $requesterId, string $actionType, string $permission, array $payload, ?int $amountMinor = null, ?string $subjectType = null, ?int $subjectId = null, ?string $reason = null): string
    {
        if (! PermissionMatrix::exists($permission)) {
            throw new PermissionException("Unknown permission {$permission}.");
        }
        if ($subjectId !== null && DB::connection('tenant')->table('approval_requests')->where('action_type', $actionType)
            ->where('subject_type', $subjectType)->where('subject_id', $subjectId)->where('status', 'pending')
            ->where('expires_at', '>=', $this->now()->format('Y-m-d H:i:s'))->exists()) {
            throw new PermissionException('This is already waiting for approval.');
        }
        $id = (string) Str::ulid();
        $now = $this->now();
        $hours = $this->settings->int('security.approval.expiry_hours');

        DB::connection('tenant')->transaction(function () use ($id, $requesterId, $actionType, $permission, $payload, $amountMinor, $subjectType, $subjectId, $reason, $now, $hours): void {
            DB::connection('tenant')->table('approval_requests')->insert([
                'id' => $id, 'action_type' => $actionType, 'permission' => $permission,
                'subject_type' => $subjectType, 'subject_id' => $subjectId,
                'payload_hash' => self::hash($payload), 'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'amount_minor' => $amountMinor, 'requester_id' => $requesterId, 'status' => 'pending', 'reason' => $reason,
                'required_approvals' => PermissionMatrix::isDual($permission) ? 2 : 1,
                'expires_at' => $now->modify("+{$hours} hours")->format('Y-m-d H:i:s'),
                'created_at' => $now->format('Y-m-d H:i:s'), 'updated_at' => $now->format('Y-m-d H:i:s'),
            ]);
            $this->audit->record($requesterId, 'approval.requested', 'allowed', 'approval_request', null, $id, reason: $reason, meta: ['action' => $actionType, 'amount_minor' => $amountMinor]);
        });

        return $id;
    }

    public function approve(int $approverId, string $approvalId, string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new PermissionException('An approval needs a reason.');
        }

        DB::connection('tenant')->transaction(function () use ($approverId, $approvalId, $reason): void {
            $db = DB::connection('tenant');
            $req = $this->lockPending($approvalId);
            $permission = (string) $req->permission;
            $amount = $req->amount_minor === null ? null : (int) $req->amount_minor;
            $requester = (int) $req->requester_id;
            $required = (int) $req->required_approvals;

            if ($db->table('approval_decisions')->where('approval_id', $approvalId)->where('user_id', $approverId)->exists()) {
                throw new PermissionException('This approver already decided on the request.');
            }

            $self = $approverId === $requester;
            if ($self) {
                $this->assertSoleOwnerMayApprove($approverId, $permission, $amount, $required);
            }

            $decision = $this->resolver->check($approverId, $permission, null, $amount);
            if ($decision->outcome === Outcome::NeedsStepUp && $self) {
                throw new PermissionException('Self-approval needs a fresh step-up.');
            }
            if (! $decision->allowed()) {
                throw new PermissionException("Approver is not eligible: {$decision->outcome->value} {$decision->reason}");
            }

            $db->table('approval_decisions')->insert([
                'approval_id' => $approvalId, 'user_id' => $approverId, 'decision' => 'approve',
                'reason' => mb_substr($reason, 0, 255), 'self_approved' => $self, 'created_at' => $this->now()->format('Y-m-d H:i:s'),
            ]);
            $approvals = $db->table('approval_decisions')->where('approval_id', $approvalId)->where('decision', 'approve')->count();
            if ($approvals >= $required) {
                $db->table('approval_requests')->where('id', $approvalId)->update(['status' => 'approved', 'updated_at' => $this->now()->format('Y-m-d H:i:s')]);
            }
            $this->audit->record($approverId, 'approval.approved', 'allowed', 'approval_request', null, $approvalId, reason: $reason, meta: $self ? ['self_approved' => true] : []);
        });
    }

    public function reject(int $approverId, string $approvalId, string $reason): void
    {
        if (trim($reason) === '') {
            throw new PermissionException('A rejection needs a reason.');
        }
        DB::connection('tenant')->transaction(function () use ($approverId, $approvalId, $reason): void {
            $req = $this->lockPending($approvalId);
            if ((int) $req->requester_id === $approverId) {
                throw new PermissionException('Use cancel instead of rejecting your own request.');
            }
            $decision = $this->resolver->check($approverId, (string) $req->permission, null, $req->amount_minor === null ? null : (int) $req->amount_minor);
            if ($decision->outcome === Outcome::Deny) {
                throw new PermissionException('Not eligible to decide on this request.');
            }
            DB::connection('tenant')->table('approval_decisions')->insert([
                'approval_id' => $approvalId, 'user_id' => $approverId, 'decision' => 'reject',
                'reason' => mb_substr($reason, 0, 255), 'self_approved' => false, 'created_at' => $this->now()->format('Y-m-d H:i:s'),
            ]);
            DB::connection('tenant')->table('approval_requests')->where('id', $approvalId)->update(['status' => 'rejected', 'updated_at' => $this->now()->format('Y-m-d H:i:s')]);
            $this->audit->record($approverId, 'approval.rejected', 'allowed', 'approval_request', null, $approvalId, reason: $reason);
        });
    }

    public function cancel(int $requesterId, string $approvalId): void
    {
        DB::connection('tenant')->transaction(function () use ($requesterId, $approvalId): void {
            $req = $this->lockPending($approvalId);
            if ((int) $req->requester_id !== $requesterId) {
                throw new PermissionException('Only the person who asked can take a request back.');
            }
            DB::connection('tenant')->table('approval_requests')->where('id', $approvalId)->update(['status' => 'cancelled', 'updated_at' => $this->now()->format('Y-m-d H:i:s')]);
            $this->audit->record($requesterId, 'approval.cancelled', 'allowed', 'approval_request', null, $approvalId);
        });
    }

    /**
     * Called by the service that performs the approved action. Fails unless the request is approved,
     * unexpired, matches the frozen payload, and has not been used before.
     *
     * @param  array<string, mixed>  $payload
     */
    public function consume(string $approvalId, array $payload): void
    {
        DB::connection('tenant')->transaction(function () use ($approvalId, $payload): void {
            $req = DB::connection('tenant')->table('approval_requests')->where('id', $approvalId)->lockForUpdate()->first();
            if ($req === null) {
                throw new PermissionException('Unknown approval request.');
            }
            if ($req->status !== 'approved') {
                throw new PermissionException("Approval is {$req->status}, not approved.");
            }
            if ($this->expired($req->expires_at)) {
                throw new PermissionException('Approval has expired.');
            }
            if (! hash_equals((string) $req->payload_hash, self::hash($payload))) {
                throw new PermissionException('The action no longer matches what was approved; ask again.');
            }
            DB::connection('tenant')->table('approval_requests')->where('id', $approvalId)->update([
                'status' => 'executed', 'executed_at' => $this->now()->format('Y-m-d H:i:s'), 'updated_at' => $this->now()->format('Y-m-d H:i:s'),
            ]);
        });
    }

    /** @param array<string, mixed> $payload */
    public static function hash(array $payload): string
    {
        return hash('sha256', json_encode(self::canonical($payload), JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<array-key, mixed>  $v
     * @return array<array-key, mixed>
     */
    private static function canonical(array $v): array
    {
        foreach ($v as $k => $item) {
            if (is_array($item)) {
                $v[$k] = self::canonical($item);
            }
        }
        if (! array_is_list($v)) {
            ksort($v);
        }

        return $v;
    }

    private function lockPending(string $approvalId): stdClass
    {
        $req = DB::connection('tenant')->table('approval_requests')->where('id', $approvalId)->lockForUpdate()->first();
        if ($req === null) {
            throw new PermissionException('Unknown approval request.');
        }
        if ($req->status !== 'pending') {
            throw new PermissionException("Approval is already {$req->status}.");
        }
        if ($this->expired($req->expires_at)) {
            throw new PermissionException('Approval request has expired.');
        }

        return $req;
    }

    /** Marks overdue pending/approved requests expired (run from a scheduled sweep). */
    public function expireOverdue(): int
    {
        return DB::connection('tenant')->table('approval_requests')
            ->whereIn('status', ['pending', 'approved'])
            ->where('expires_at', '<', $this->now()->format('Y-m-d H:i:s'))
            ->update(['status' => 'expired', 'updated_at' => $this->now()->format('Y-m-d H:i:s')]);
    }

    private function expired(mixed $expiresAt): bool
    {
        $at = new \DateTimeImmutable((string) $expiresAt, new \DateTimeZone('UTC'));

        return $at->getTimestamp() < $this->clock->now()->getTimestamp();
    }

    /** Self-approval exists only for the one-person ISP (docs/13 §৬). */
    private function assertSoleOwnerMayApprove(int $userId, string $permission, ?int $amount, int $required): void
    {
        if ($required > 1) {
            throw new PermissionException('Dual-approval actions cannot be self-approved.');
        }
        if (! $this->settings->bool('security.approval.sole_owner_self_approve')) {
            throw new PermissionException('Requester and approver must differ.');
        }
        if (! in_array('owner', $this->resolver->roleCodes($userId), true)) {
            throw new PermissionException('Requester and approver must differ.');
        }
        if (! $this->stepUp->isFresh($userId)) {
            throw new PermissionException('Self-approval needs a fresh step-up.');
        }

        $others = DB::connection('tenant')->table('user_roles')
            ->join('role_permissions', 'role_permissions.role_id', '=', 'user_roles.role_id')
            ->where('role_permissions.permission', $permission)->where('user_roles.user_id', '!=', $userId)
            ->distinct()->pluck('user_roles.user_id');
        foreach ($others as $other) {
            $outcome = $this->resolver->check((int) $other, $permission, null, $amount)->outcome;
            if ($outcome === Outcome::Allow || $outcome === Outcome::NeedsStepUp) {
                throw new PermissionException('Another eligible approver exists; self-approval is not allowed.');
            }
        }
    }

    private function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'));
    }
}
