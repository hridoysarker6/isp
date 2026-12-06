<?php

declare(strict_types=1);

namespace App\Domain\Payments;

use App\Domain\Billing\BusinessClock;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use Illuminate\Support\Facades\DB;

/** A counter shift: open with a float, take cash, close by counting the drawer (docs/11 §৮). */
final class TellerSessions
{
    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly BusinessClock $clock,
    ) {}

    public function open(int $actorId, int $moneyAccountId, int $openingMinor = 0): int
    {
        $this->authorizer->ensure($actorId, 'teller.session.open');
        $db = DB::connection('tenant');
        $account = $db->table('money_accounts')->where('id', $moneyAccountId)->where('is_active', true)->first() ?? throw new PermissionException('Unknown money account.');
        if (! in_array($account->kind, ['cash_drawer', 'collector'], true)) {
            throw new PermissionException('A teller session needs a cash drawer.');
        }
        if ($openingMinor < 0) {
            throw new PermissionException('The opening cash cannot be negative.');
        }
        if ($db->table('teller_sessions')->where('money_account_id', $moneyAccountId)->where('status', 'open')->exists()) {
            throw new PermissionException('This drawer already has an open session.');
        }
        $id = (int) $db->table('teller_sessions')->insertGetId(['user_id' => $actorId, 'money_account_id' => $moneyAccountId, 'opening_minor' => $openingMinor, 'status' => 'open', 'opened_at' => $this->clock->nowUtc()]);
        $this->audit->record($actorId, 'teller.opened', 'allowed', 'teller_session', $id, meta: ['opening_minor' => $openingMinor]);

        return $id;
    }

    /** @return array{expected_minor: int, counted_minor: int, difference_minor: int} */
    public function close(int $actorId, int $sessionId, int $countedMinor, ?string $note = null): array
    {
        $this->authorizer->ensure($actorId, 'teller.session.close');

        return DB::connection('tenant')->transaction(function () use ($actorId, $sessionId, $countedMinor, $note): array {
            $db = DB::connection('tenant');
            $s = $db->table('teller_sessions')->where('id', $sessionId)->lockForUpdate()->first() ?? throw new PermissionException('Unknown session.');
            if ($s->status !== 'open' || (int) $s->user_id !== $actorId) {
                throw new PermissionException('Only the person who opened a session can close it, and only once.');
            }
            $taken = (int) $db->table('payments')->where('teller_session_id', $sessionId)->where('status', 'completed')->where('method', 'cash')->sum('amount_minor');
            $expected = (int) $s->opening_minor + $taken;
            $db->table('teller_sessions')->where('id', $sessionId)->update(['status' => 'closed', 'closed_at' => $this->clock->nowUtc(), 'expected_minor' => $expected,
                'counted_minor' => $countedMinor, 'difference_minor' => $countedMinor - $expected, 'note' => $note === null ? null : mb_substr($note, 0, 255)]);
            $this->audit->record($actorId, 'teller.closed', 'allowed', 'teller_session', $sessionId, meta: ['expected_minor' => $expected, 'counted_minor' => $countedMinor]);

            return ['expected_minor' => $expected, 'counted_minor' => $countedMinor, 'difference_minor' => $countedMinor - $expected];
        });
    }

    public function openFor(int $userId): ?int
    {
        $id = DB::connection('tenant')->table('teller_sessions')->where('user_id', $userId)->where('status', 'open')->value('id');

        return $id === null ? null : (int) $id;
    }
}
