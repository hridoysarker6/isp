<?php

declare(strict_types=1);

namespace App\Domain\Service;

use App\Domain\Billing\BusinessClock;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use App\Domain\Permissions\ScopedQuery;
use App\Domain\Settings\SettingsResolver;
use App\Domain\Sms\Messaging;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * What staff can do to a line by hand: promise, exempt, pause, block, force sync (docs/12 §৯).
 * None of them sets a level. They add or remove a hold, a promise or an exemption, and the engine decides.
 */
final class ServiceActions
{
    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly ScopedQuery $scoped,
        private readonly ConnectionStateService $state,
        private readonly Reactivation $reactivation,
        private readonly SettingsResolver $settings,
        private readonly Messaging $sms,
        private readonly BusinessClock $clock,
    ) {}

    /** "I will pay by the 20th": the line stays on until then; the invoice and expiry never change. */
    public function promise(int $actorId, int $connectionId, string $until, ?string $note = null): int
    {
        ['conn' => $conn, 'date' => $date, 'days' => $days] = $this->assertPromisable($actorId, $connectionId, $until);
        $this->authorizer->ensure($actorId, 'service.promise', amount: $days);
        $db = DB::connection('tenant');

        return $db->transaction(function () use ($actorId, $conn, $date, $note): int {
            $db = DB::connection('tenant');
            $id = (int) $db->table('promises')->insertGetId(['connection_id' => $conn->id, 'customer_id' => $conn->customer_id, 'promised_until' => $date->toDateString(),
                'note' => $note === null ? null : mb_substr($note, 0, 255), 'created_by' => $actorId, 'created_at' => $this->clock->nowUtc()]);
            foreach ($db->table('connection_holds')->where('connection_id', $conn->id)->whereNull('cleared_at')->whereIn('reason_code', ServiceStateResolver::BILLING_REASONS)->pluck('reason_code') as $reason) {
                $this->state->updateHold((int) $conn->id, (string) $reason, null, $this->reactivation->endOfDay($date), true, 'promise', $actorId);
            }
            $this->audit->record($actorId, 'promise.created', 'allowed', 'connection', (int) $conn->id, meta: ['until' => $date->toDateString()]);
            $this->sms->queue((int) $conn->customer_id, 'promise_noted', ['until' => $date->toDateString()], "promise:{$id}", urgent: true);

            return $id;
        });
    }

    /**
     * Whether this promise could be made at all, whoever makes it. The role's own day limit is not judged here: a promise
     * past it is sent for approval.
     *
     * @return array{conn: stdClass, date: CarbonImmutable, days: int}
     */
    public function assertPromisable(int $actorId, int $connectionId, string $until): array
    {
        $conn = $this->connection($actorId, $connectionId, 'service.promise');
        $today = $this->clock->today();
        $date = $this->date($until);
        $days = (int) $today->diffInDays($date, false);
        if ($days < 1) {
            throw new PermissionException('A promise must end after today.');
        }
        if ($days > $this->settings->int('promise.max_days')) {
            throw new PermissionException(__('A promise cannot be longer than :days days.', ['days' => $this->settings->int('promise.max_days')]));
        }
        $db = DB::connection('tenant');
        if ($db->table('promises')->where('connection_id', $connectionId)->where('status', 'active')->exists()) {
            throw new PermissionException('This connection already has a promise running.');
        }
        $monthStart = $today->startOfMonth()->toDateString();
        if ($db->table('promises')->where('connection_id', $connectionId)->where('created_at', '>=', $monthStart.' 00:00:00')->count() >= $this->settings->int('promise.max_per_month')) {
            throw new PermissionException('This connection has used all its promises for the month.');
        }

        return ['conn' => $conn, 'date' => $date, 'days' => $days];
    }

    public function cancelPromise(int $actorId, int $promiseId): void
    {
        $p = DB::connection('tenant')->table('promises')->where('id', $promiseId)->where('status', 'active')->first() ?? throw new PermissionException('No such running promise.');
        $this->connection($actorId, (int) $p->connection_id, 'service.promise');
        DB::connection('tenant')->transaction(function () use ($actorId, $p): void {
            DB::connection('tenant')->table('promises')->where('id', $p->id)->update(['status' => 'cancelled', 'closed_at' => $this->clock->nowUtc()]);
            foreach (DB::connection('tenant')->table('connection_holds')->where('connection_id', $p->connection_id)->whereNull('cleared_at')->whereIn('reason_code', ServiceStateResolver::BILLING_REASONS)->pluck('reason_code') as $reason) {
                $this->state->updateHold((int) $p->connection_id, (string) $reason, null, null, true, 'promise', $actorId);
            }
            $this->audit->record($actorId, 'promise.cancelled', 'allowed', 'promise', (int) $p->id);
        });
    }

    /**
     * Closes promises that ran out: kept if the money came, broken if not. The line goes back under the normal rules.
     *
     * @return array{kept: int, broken: int}
     */
    public function closeExpiredPromises(): array
    {
        $db = DB::connection('tenant');
        $out = ['kept' => 0, 'broken' => 0];
        foreach ($db->table('promises')->where('status', 'active')->where('promised_until', '<', $this->clock->today()->toDateString())->get() as $p) {
            $this->reactivation->maintain((int) $p->connection_id, 'promise');
            $stillHeld = $db->table('connection_holds')->where('connection_id', $p->connection_id)->whereNull('cleared_at')->whereIn('reason_code', ServiceStateResolver::BILLING_REASONS)->exists();
            $status = $stillHeld ? 'broken' : 'kept';
            $db->table('promises')->where('id', $p->id)->update(['status' => $status, 'closed_at' => $this->clock->nowUtc()]);
            $out[$status]++;
        }

        return $out;
    }

    /** VIP, corporate, government: a named exception with a reason and an end date, never a tag (docs/12 §৬.৫). */
    public function exempt(int $actorId, int $connectionId, string $reason, string $expiresOn, string $mode = 'skip'): int
    {
        $this->connection($actorId, $connectionId, 'service.exempt');
        $this->authorizer->ensure($actorId, 'service.exempt');
        $date = $this->date($expiresOn);
        if (trim($reason) === '' || mb_strlen($reason) < 5) {
            throw new PermissionException('Give a reason of at least a few words.');
        }
        if (! in_array($mode, ['skip', 'notify_only'], true)) {
            throw new PermissionException('Unknown exemption mode.');
        }
        if ($date <= $this->clock->today()) {
            throw new PermissionException('An exemption must end in the future.');
        }
        $id = (int) DB::connection('tenant')->table('suspension_exemptions')->insertGetId(['connection_id' => $connectionId, 'mode' => $mode, 'reason' => mb_substr($reason, 0, 255),
            'expires_on' => $date->toDateString(), 'created_by' => $actorId, 'approved_by' => $actorId, 'created_at' => $this->clock->nowUtc()]);
        $this->audit->record($actorId, 'exemption.created', 'allowed', 'connection', $connectionId, meta: ['expires_on' => $date->toDateString(), 'mode' => $mode]);

        return $id;
    }

    public function revokeExemption(int $actorId, int $exemptionId): void
    {
        $this->authorizer->ensure($actorId, 'service.exempt');
        $n = DB::connection('tenant')->table('suspension_exemptions')->where('id', $exemptionId)->whereNull('revoked_at')->update(['revoked_at' => $this->clock->nowUtc(), 'revoked_by' => $actorId]);
        if ($n === 0) {
            throw new PermissionException('No such active exemption.');
        }
        $this->audit->record($actorId, 'exemption.revoked', 'allowed', 'suspension_exemption', $exemptionId);
    }

    /** A staff block, with a reason. Payment never lifts it. */
    public function block(int $actorId, int $connectionId, string $reason, string $level = 'disabled', ?string $until = null): void
    {
        $this->connection($actorId, $connectionId, 'service.hold.manual');
        if (mb_strlen(trim($reason)) < 5) {
            throw new PermissionException('Give a reason for the block.');
        }
        if (! in_array($level, ['restricted', 'disabled'], true)) {
            throw new PermissionException('A block is restricted or disabled.');
        }
        $expires = $until === null || $until === '' ? null : $this->reactivation->endOfDay($this->date($until));
        $created = $this->state->addHold($connectionId, 'manual_admin', $level, 'user', $actorId, $reason, $expires, null, [], 'manual');
        if (! $created) {
            throw new PermissionException('This connection is already blocked.');
        }
        $this->audit->record($actorId, 'connection.blocked', 'allowed', 'connection', $connectionId, reason: $reason, meta: ['level' => $level]);
    }

    public function unblock(int $actorId, int $connectionId): void
    {
        $this->connection($actorId, $connectionId, 'service.unblock');
        if (! $this->state->clearHold($connectionId, 'manual_admin', $actorId, 'manual')) {
            throw new PermissionException('This connection has no manual block.');
        }
        $this->audit->record($actorId, 'connection.unblocked', 'allowed', 'connection', $connectionId);
    }

    /** A customer away for a while: the line is switched off, and comes back on its own date (docs/12 §৯). */
    public function pause(int $actorId, int $connectionId, string $until, ?string $note = null): void
    {
        $conn = $this->connection($actorId, $connectionId, 'service.pause');
        $date = $this->date($until);
        $today = $this->clock->today();
        $days = (int) $today->diffInDays($date, false);
        if ($conn->status !== 'active') {
            throw new PermissionException('Only a running connection can be paused.');
        }
        if ($days < 1 || $days > $this->settings->int('pause.max_days')) {
            throw new PermissionException(__('A pause is between 1 and :days days.', ['days' => $this->settings->int('pause.max_days')]));
        }
        DB::connection('tenant')->transaction(function () use ($actorId, $conn, $date, $note, $today): void {
            DB::connection('tenant')->table('connections')->where('id', $conn->id)->update(['status' => 'paused', 'updated_at' => $this->clock->nowUtc()]);
            $this->state->addHold((int) $conn->id, 'customer_pause', 'disabled', 'user', $actorId, $note, $this->reactivation->endOfDay($date->subDay()), null, ['paused_on' => $today->toDateString(), 'until' => $date->toDateString()], 'pause');
            $this->audit->record($actorId, 'connection.paused', 'allowed', 'connection', (int) $conn->id, meta: ['until' => $date->toDateString()]);
        });
    }

    public function resume(int $actorId, int $connectionId): void
    {
        $conn = $this->connection($actorId, $connectionId, 'service.pause');
        if ($conn->status !== 'paused') {
            throw new PermissionException('This connection is not paused.');
        }
        $this->resumeOne($conn, $actorId);
    }

    /** Daily: lines whose pause date has come go back on. @return int resumed */
    public function resumePaused(): int
    {
        $n = 0;
        $db = DB::connection('tenant');
        foreach ($db->table('connections')->where('status', 'paused')->get() as $conn) {
            $hold = $db->table('connection_holds')->where('connection_id', $conn->id)->where('reason_code', 'customer_pause')->whereNull('cleared_at')->first();
            if ($hold === null || ($hold->expires_at !== null && $hold->expires_at <= $this->clock->nowUtc())) {
                $this->resumeOne($conn, null);
                $n++;
            }
        }

        return $n;
    }

    public function forceSync(int $actorId, int $connectionId): void
    {
        $this->connection($actorId, $connectionId, 'service.force_sync');
        if (! $this->state->resync($connectionId, 'manual', $actorId)) {
            throw new PermissionException('This connection has no router or username to sync.');
        }
        $this->audit->record($actorId, 'connection.force_sync', 'allowed', 'connection', $connectionId);
    }

    /** Open or close an area-wide problem. While open, nobody there is cut for unpaid bills. */
    public function openOutage(int $actorId, string $title, ?int $popId = null): int
    {
        $this->authorizer->ensure($actorId, 'service.hold.manual');
        $id = (int) DB::connection('tenant')->table('service_outages')->insertGetId(['pop_id' => $popId, 'title' => mb_substr($title, 0, 160), 'started_at' => $this->clock->nowUtc(), 'created_by' => $actorId]);
        $this->audit->record($actorId, 'outage.opened', 'allowed', 'service_outage', $id, meta: ['pop_id' => $popId]);

        return $id;
    }

    public function closeOutage(int $actorId, int $outageId): void
    {
        $this->authorizer->ensure($actorId, 'service.hold.manual');
        $n = DB::connection('tenant')->table('service_outages')->where('id', $outageId)->whereNull('ended_at')->update(['ended_at' => $this->clock->nowUtc()]);
        if ($n === 0) {
            throw new PermissionException('No such open outage.');
        }
        $this->audit->record($actorId, 'outage.closed', 'allowed', 'service_outage', $outageId);
    }

    private function resumeOne(stdClass $conn, ?int $actorId): void
    {
        DB::connection('tenant')->transaction(function () use ($conn, $actorId): void {
            $db = DB::connection('tenant');
            $hold = $db->table('connection_holds')->where('connection_id', $conn->id)->where('reason_code', 'customer_pause')->orderByDesc('id')->first();
            $meta = $hold?->meta === null ? [] : (array) json_decode((string) $hold->meta, true);
            $set = ['status' => 'active', 'updated_at' => $this->clock->nowUtc()];
            if ($conn->billing_type === 'recharge' && $conn->expires_on !== null && $this->settings->bool('pause.extend_validity') && isset($meta['paused_on'])) {
                // the days switched off do not count against paid time
                $away = (int) CarbonImmutable::parse((string) $meta['paused_on'], 'UTC')->diffInDays($this->clock->today());
                $set['expires_on'] = CarbonImmutable::parse((string) $conn->expires_on, 'UTC')->addDays(max(0, $away))->toDateString();
                $set['paid_until'] = $set['expires_on'];
            }
            $db->table('connections')->where('id', $conn->id)->update($set);
            $this->state->clearHold((int) $conn->id, 'customer_pause', $actorId, 'pause');
            $this->audit->record($actorId, 'connection.resumed', 'allowed', 'connection', (int) $conn->id);
        });
    }

    private function connection(int $actorId, int $connectionId, string $permission): stdClass
    {
        $this->authorizer->ensure($actorId, $permission);
        $conn = DB::connection('tenant')->table('connections')->where('id', $connectionId)->first() ?? throw new PermissionException('Unknown connection.');
        $q = DB::connection('tenant')->table('customers')->where('id', $conn->customer_id);
        if ($this->scoped->apply($q, $actorId, $permission)->doesntExist()) {
            throw new PermissionException('Unknown connection.');
        }

        return $conn;
    }

    private function date(string $value): CarbonImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            throw new PermissionException('Give the date as YYYY-MM-DD.');
        }

        return CarbonImmutable::parse($value, 'UTC');
    }
}
