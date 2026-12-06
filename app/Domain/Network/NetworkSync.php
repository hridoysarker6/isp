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
 * Turns what we want (packages, customers) into router commands. Nothing here touches a router:
 * everything is queued, so shadow mode, the breaker and fail-open apply to it for free.
 */
final class NetworkSync
{
    public const RESTRICTED_PROFILE = 'restricted';

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly NetworkCommands $commands,
        private readonly TenantCipher $cipher,
        private readonly ClockInterface $clock,
    ) {}

    public static function profileName(string $packageCode): string
    {
        return 'pkg-'.strtolower($packageCode);
    }

    /** RouterOS rate-limit is rx/tx from the router's side: upload/download. */
    public static function rateLimit(int $downKbps, int $upKbps): string
    {
        return "{$upKbps}k/{$downKbps}k";
    }

    public function assignRouter(int $actorId, int $connectionId, ?int $routerId): void
    {
        $this->authorizer->ensure($actorId, 'routers.manage');
        $db = DB::connection('tenant');
        if ($routerId !== null && ! $db->table('routers')->where('id', $routerId)->exists()) {
            throw new PermissionException('Router not found.');
        }
        if ($db->table('connections')->where('id', $connectionId)->update(['router_id' => $routerId, 'updated_at' => $this->now()]) === 0) {
            throw new PermissionException('Connection not found.');
        }
        $this->audit->record($actorId, 'connection.router_assigned', 'allowed', 'connection', $connectionId, meta: ['router_id' => $routerId]);
    }

    /** One profile per active PPPoE package, plus the walled-garden profile. @return int commands queued */
    public function syncProfiles(int $actorId, int $routerId, ?string $pool = null): int
    {
        $this->authorizer->ensure($actorId, 'routers.manage');
        $this->router($routerId);
        $db = DB::connection('tenant');
        $n = 0;
        foreach ($db->table('packages')->where('type', 'pppoe')->where('is_active', true)->get() as $p) {
            $rate = self::rateLimit((int) $p->speed_down_kbps, (int) $p->speed_up_kbps);
            $name = self::profileName((string) $p->code);
            $this->commands->enqueue($routerId, 'ensure_profile', ['name' => $name, 'rate_limit' => $rate, 'pool' => $pool], 'profile:'.$routerId.':'.$p->id.':'.md5($rate.'|'.$pool), by: 'user', userId: $actorId);
            $db->table('router_profiles')->updateOrInsert(['router_id' => $routerId, 'name' => $name], ['package_id' => $p->id, 'rate_limit' => $rate, 'address_pool' => $pool, 'restricted' => false]);
            $n++;
        }
        $this->commands->enqueue($routerId, 'ensure_profile', ['name' => self::RESTRICTED_PROFILE, 'rate_limit' => '64k/64k', 'pool' => $pool], 'profile:'.$routerId.':restricted:'.md5((string) $pool), by: 'user', userId: $actorId);
        $db->table('router_profiles')->updateOrInsert(['router_id' => $routerId, 'name' => self::RESTRICTED_PROFILE], ['package_id' => null, 'rate_limit' => '64k/64k', 'address_pool' => $pool, 'restricted' => true]);
        $this->audit->record($actorId, 'router.profiles_synced', 'allowed', 'router', $routerId, meta: ['queued' => $n + 1]);

        return $n + 1;
    }

    /** Queue a PPPoE secret for every active connection on this router. @return int commands queued */
    public function syncSecrets(int $actorId, int $routerId): int
    {
        $this->authorizer->ensure($actorId, 'routers.manage');
        $this->router($routerId);
        $n = 0;
        $rows = DB::connection('tenant')->table('connections')->join('packages', 'packages.id', '=', 'connections.package_id')
            ->where('connections.router_id', $routerId)->where('connections.status', 'active')->whereNotNull('connections.pppoe_username')
            ->get(['connections.id', 'connections.pppoe_username', 'connections.pppoe_password_encrypted', 'connections.static_ip', 'connections.state_version', 'packages.code']);
        foreach ($rows as $c) {
            $payload = ['username' => $c->pppoe_username, 'profile' => self::profileName((string) $c->code), 'static_ip' => $c->static_ip];
            if ($c->pppoe_password_encrypted !== null) {
                // stays encrypted in the queue; the runner decrypts it only to hand it to the driver
                $payload['password_encrypted'] = $this->cipher->encrypt($this->cipher->decrypt((string) $c->pppoe_password_encrypted));
            }
            $this->commands->enqueue($routerId, 'create_secret', $payload, "svc:{$c->id}:{$c->state_version}:create", (int) $c->id, 'user', $actorId);
            $n++;
        }
        $this->audit->record($actorId, 'router.secrets_synced', 'allowed', 'router', $routerId, meta: ['queued' => $n]);

        return $n;
    }

    private function router(int $id): void
    {
        if (! DB::connection('tenant')->table('routers')->where('id', $id)->exists()) {
            throw new PermissionException('Router not found.');
        }
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
