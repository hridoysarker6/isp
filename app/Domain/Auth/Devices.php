<?php

declare(strict_types=1);

namespace App\Domain\Auth;

use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Psr\Clock\ClockInterface;
use stdClass;

/**
 * Phones that may use the field apps (docs/13 §১২). A phone asks to be added, an admin approves it, and every request after that
 * carries a secret only that phone holds. A lost phone is revoked and its secret stops working at once.
 */
final class Devices
{
    public const COOKIE = 'isp_device';

    /** A person with more waiting or approved phones than this has to have one revoked first. */
    private const MAX_LIVE = 3;

    public function __construct(private readonly Authorizer $authorizer, private readonly AuditLogger $audit, private readonly ClockInterface $clock) {}

    /** The secret this request carries, if any. */
    public static function secretOf(Request $request): ?string
    {
        $c = $request->cookie(self::COOKIE);

        return is_string($c) ? $c : null;
    }

    /** Asks for this phone to be added. Returns the secret, shown once: the caller puts it in the phone's cookie. */
    public function request(int $userId, string $label, ?string $userAgent): string
    {
        $label = trim($label);
        if ($label === '' || mb_strlen($label) > 80) {
            throw new PermissionException('Give this phone a short name.');
        }
        $db = DB::connection('tenant');
        if ($db->table('user_devices')->where('user_id', $userId)->whereIn('status', ['pending', 'approved'])->count() >= self::MAX_LIVE) {
            throw new PermissionException('Too many phones for this login. Ask the ISP to remove an old one.');
        }
        $secret = Str::random(48);
        $id = (int) $db->table('user_devices')->insertGetId([
            'user_id' => $userId, 'token_hash' => hash('sha256', $secret), 'label' => $label, 'user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 255),
            'status' => 'pending', 'created_at' => $this->now(),
        ]);
        $this->audit->record($userId, 'device.requested', 'allowed', 'device', $id, meta: ['label' => $label]);

        return $secret;
    }

    /** The phone this user is signing in from, if the secret is theirs. */
    public function find(int $userId, ?string $secret): ?stdClass
    {
        if ($secret === null || $secret === '') {
            return null;
        }
        $row = DB::connection('tenant')->table('user_devices')->where('token_hash', hash('sha256', $secret))->where('user_id', $userId)->first();
        if ($row !== null && ($row->last_seen_at === null || $row->last_seen_at < $this->clock->now()->modify('-5 minutes')->format('Y-m-d H:i:s'))) {
            DB::connection('tenant')->table('user_devices')->where('id', $row->id)->update(['last_seen_at' => $this->now()]);
        }

        return $row;
    }

    /** @return list<array<string, mixed>> */
    public function list(int $actorId): array
    {
        $this->authorizer->ensure($actorId, 'devices.manage', readOnly: true);

        return array_values(DB::connection('tenant')->table('user_devices')->join('users', 'users.id', '=', 'user_devices.user_id')
            ->orderByRaw("FIELD(user_devices.status, 'pending', 'approved', 'revoked')")->orderByDesc('user_devices.id')->limit(200)
            ->get(['user_devices.id', 'user_devices.label', 'user_devices.status', 'user_devices.user_agent', 'user_devices.last_seen_at', 'user_devices.created_at', 'users.name as user_name', 'users.email'])
            ->map(fn (stdClass $r): array => (array) $r)->all());
    }

    public function approve(int $actorId, int $id): void
    {
        $this->authorizer->ensure($actorId, 'devices.manage');
        $d = $this->find2($id);
        if ($d->status !== 'pending') {
            throw new PermissionException('Only a waiting phone can be approved.');
        }
        if ((int) $d->user_id === $actorId) {
            throw new PermissionException('You cannot approve your own phone.');
        }
        $this->decide($actorId, $id, 'approved', 'device.approved');
    }

    /** Turns a phone off for good (lost, sold, left the company). Waiting phones can be refused the same way. */
    public function revoke(int $actorId, int $id): void
    {
        $this->authorizer->ensure($actorId, 'devices.manage');
        $d = $this->find2($id);
        if ($d->status === 'revoked') {
            return;
        }
        $this->decide($actorId, $id, 'revoked', 'device.revoked');
    }

    private function decide(int $actorId, int $id, string $status, string $action): void
    {
        DB::connection('tenant')->table('user_devices')->where('id', $id)->update(['status' => $status, 'decided_by' => $actorId, 'decided_at' => $this->now()]);
        $this->audit->record($actorId, $action, 'allowed', 'device', $id);
    }

    private function find2(int $id): stdClass
    {
        return DB::connection('tenant')->table('user_devices')->where('id', $id)->first() ?? throw new PermissionException('Unknown phone.');
    }

    private function now(): string
    {
        return $this->clock->now()->format('Y-m-d H:i:s');
    }
}
