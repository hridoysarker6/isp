<?php

declare(strict_types=1);

namespace App\Domain\Network;

use App\Domain\Encryption\TenantCipher;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

/**
 * A copy of a router's PPPoE setup, taken before cutover or by hand. The copy holds passwords,
 * so it is stored encrypted. Rolling back never deletes anything: it re-creates what is missing
 * and restores profile and on/off state, all through the outbox.
 */
final class Snapshots
{
    public function __construct(
        private readonly NetworkDriver $driver,
        private readonly Routers $routers,
        private readonly NetworkCommands $commands,
        private readonly TenantCipher $cipher,
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
    ) {}

    public function take(int $actorId, int $routerId, string $kind = 'manual'): int
    {
        $this->authorizer->ensure($actorId, 'routers.manage');
        if (! in_array($kind, ['pre_cutover', 'manual'], true)) {
            throw new PermissionException('Snapshot kind must be pre_cutover or manual.');
        }
        $target = $this->routers->target($this->routers->find($routerId));
        try {
            $content = ['secrets' => $this->driver->secrets($target), 'profiles' => $this->driver->profiles($target), 'pools' => $this->driver->pools($target)];
        } catch (RouterUnreachable $e) {
            throw new PermissionException(__('Could not read the router: :why', ['why' => $e->getMessage()]));
        }
        $id = (int) DB::connection('tenant')->table('router_snapshots')->insertGetId([
            'router_id' => $routerId, 'kind' => $kind, 'content' => $this->cipher->encrypt(json_encode($content, JSON_THROW_ON_ERROR)),
            'secret_count' => count($content['secrets']), 'taken_by' => $actorId, 'taken_at' => $this->now(),
        ]);
        $this->audit->record($actorId, 'router.snapshot_taken', 'allowed', 'router', $routerId, meta: ['snapshot' => $id, 'kind' => $kind, 'secrets' => count($content['secrets'])]);

        return $id;
    }

    /** @return array<int, array<string, mixed>> */
    public function list(int $actorId, int $routerId): array
    {
        $this->authorizer->ensure($actorId, 'routers.view', readOnly: true);

        return DB::connection('tenant')->table('router_snapshots')->where('router_id', $routerId)->orderByDesc('id')->limit(20)
            ->get(['id', 'kind', 'secret_count', 'taken_at'])->map(fn (\stdClass $r): array => (array) $r)->all();
    }

    /** @return int commands queued */
    public function rollback(int $actorId, int $routerId, int $snapshotId): int
    {
        $this->authorizer->ensure($actorId, 'migration.run');
        $snap = DB::connection('tenant')->table('router_snapshots')->where('id', $snapshotId)->where('router_id', $routerId)->first()
            ?? throw new PermissionException('Snapshot not found.');
        /** @var array{secrets: list<array{name: string, profile: string, disabled: bool, password: ?string}>} $content */
        $content = json_decode($this->cipher->decrypt((string) $snap->content), true, 512, JSON_THROW_ON_ERROR);
        try {
            $now = collect($this->driver->secrets($this->routers->target($this->routers->find($routerId))))->keyBy('name');
        } catch (RouterUnreachable $e) {
            throw new PermissionException(__('Could not read the router: :why', ['why' => $e->getMessage()]));
        }

        $run = hrtime(true);
        $n = 0;
        foreach ($content['secrets'] as $s) {
            $cur = $now->get($s['name']);
            $key = "rollback:{$snapshotId}:{$run}:{$s['name']}";
            if ($cur === null) {
                $payload = ['username' => $s['name'], 'profile' => $s['profile']];
                if ($s['password'] !== null) {
                    $payload['password_encrypted'] = $this->cipher->encrypt($s['password']);
                }
                $this->commands->enqueue($routerId, 'create_secret', $payload, $key.':create', by: 'user', userId: $actorId);
                $n++;
                if ($s['disabled']) {
                    $this->commands->enqueue($routerId, 'disable_secret', ['username' => $s['name']], $key.':disable', by: 'user', userId: $actorId);
                    $n++;
                }

                continue;
            }
            if ($cur['profile'] !== $s['profile']) {
                $this->commands->enqueue($routerId, 'set_profile', ['username' => $s['name'], 'profile' => $s['profile']], $key.':profile', by: 'user', userId: $actorId);
                $n++;
            }
            if ($cur['disabled'] !== $s['disabled']) {
                $this->commands->enqueue($routerId, $s['disabled'] ? 'disable_secret' : 'enable_secret', ['username' => $s['name']], $key.':state', by: 'user', userId: $actorId);
                $n++;
            }
        }
        $this->audit->record($actorId, 'router.rollback_requested', 'allowed', 'router', $routerId, meta: ['snapshot' => $snapshotId, 'queued' => $n]);

        return $n;
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
