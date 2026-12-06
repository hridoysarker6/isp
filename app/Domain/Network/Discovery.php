<?php

declare(strict_types=1);

namespace App\Domain\Network;

use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

/**
 * Read-only look at an existing router: what secrets, profiles and pools it has, and how that
 * lines up with our customers. Writes only to our own tables; the router is never changed.
 */
final class Discovery
{
    public function __construct(
        private readonly NetworkDriver $driver,
        private readonly Routers $routers,
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
    ) {}

    /** @return array{secrets: int, matched: int, unknown: list<string>, missing: list<string>, profiles: int, pools: int} */
    public function scan(int $actorId, int $routerId): array
    {
        $this->authorizer->ensure($actorId, 'routers.manage');
        $row = $this->routers->find($routerId);
        $target = $this->routers->target($row);
        try {
            $secrets = $this->driver->secrets($target);
            $profiles = $this->driver->profiles($target);
            $pools = $this->driver->pools($target);
        } catch (RouterUnreachable $e) {
            throw new PermissionException(__('Could not read the router: :why', ['why' => $e->getMessage()]));
        }
        $db = DB::connection('tenant');
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');

        foreach ($profiles as $p) {
            $db->table('router_profiles')->updateOrInsert(['router_id' => $routerId, 'name' => $p['name']], ['rate_limit' => $p['rate_limit'], 'address_pool' => $p['pool'], 'synced_at' => $now]);
        }
        foreach ($pools as $p) {
            $db->table('ip_pools')->updateOrInsert(['router_id' => $routerId, 'name' => $p['name']], ['range' => $p['range']]);
        }

        $names = array_column($secrets, 'name');
        $ours = $db->table('connections')->where('router_id', $routerId)->whereNotNull('pppoe_username')->whereNot('status', 'terminated')->pluck('pppoe_username')->all();
        $all = $db->table('connections')->whereNotNull('pppoe_username')->pluck('pppoe_username')->all();
        $unknown = array_values(array_diff($names, $all));
        $missing = array_values(array_diff($ours, $names));
        $this->audit->record($actorId, 'router.discovered', 'allowed', 'router', $routerId, meta: ['secrets' => count($secrets), 'unknown' => count($unknown)]);

        return ['secrets' => count($secrets), 'matched' => count(array_intersect($names, $all)), 'unknown' => array_slice($unknown, 0, 50), 'missing' => array_slice($missing, 0, 50), 'profiles' => count($profiles), 'pools' => count($pools)];
    }
}
