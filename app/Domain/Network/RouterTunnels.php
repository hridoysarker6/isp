<?php

declare(strict_types=1);

namespace App\Domain\Network;

use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Psr\Clock\ClockInterface;

/**
 * The VPN path to a router (docs/03). One tunnel per router, addressed from a single platform-wide
 * plan so two ISPs with the same private subnet never clash. The router's private key is shown once
 * inside the setup script and is never stored here.
 */
final class RouterTunnels
{
    /** A tunnel with no handshake for this long is "down". */
    public const STALE_SECONDS = 180;

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly TenantContext $context,
        private readonly ClockInterface $clock,
    ) {}

    /**
     * Create the tunnel, or rotate its key if it exists. Returns the RouterOS script to paste on the router.
     *
     * @return array{tunnel_ip: string, script: string}
     */
    public function provision(int $actorId, int $routerId): array
    {
        $this->authorizer->ensure($actorId, 'routers.manage');
        $tdb = DB::connection('tenant');
        $router = $tdb->table('routers')->where('id', $routerId)->first() ?? throw new PermissionException('Router not found.');
        if ($router->connectivity !== 'vpn') {
            throw new PermissionException('This router uses a public API address, it does not need a tunnel.');
        }
        $uuid = $router->tunnel_uuid ?? (string) Str::uuid();
        $secret = random_bytes(32);
        $secret[0] = chr(ord($secret[0]) & 248);
        $secret[31] = chr((ord($secret[31]) & 127) | 64); // curve25519 clamping, what WireGuard expects
        $private = base64_encode($secret);
        $public = base64_encode(sodium_crypto_scalarmult_base($secret));
        $now = $this->now();
        $central = DB::connection('central');

        $row = $central->table('router_tunnels')->where('router_uuid', $uuid)->first();
        if ($row === null) {
            $ip = $this->nextIp();
            $central->table('router_tunnels')->insert([
                'tenant_id' => $this->context->current()->id, 'router_uuid' => $uuid, 'kind' => 'wireguard', 'peer_public_key' => $public,
                'tunnel_ip' => $ip, 'allowed_ips' => $ip.'/32', 'status' => 'pending', 'created_at' => $now, 'updated_at' => $now,
            ]);
        } else {
            $ip = (string) $row->tunnel_ip;
            $central->table('router_tunnels')->where('id', $row->id)->update(['peer_public_key' => $public, 'rotated_at' => $now, 'status' => 'pending', 'last_handshake_at' => null, 'updated_at' => $now]);
        }
        $tdb->table('routers')->where('id', $routerId)->update(['tunnel_uuid' => $uuid, 'host' => $ip, 'updated_at' => $now]);
        $this->audit->record($actorId, $row === null ? 'router.tunnel_created' : 'router.tunnel_rotated', 'allowed', 'router', $routerId, meta: ['tunnel_ip' => $ip]);

        return ['tunnel_ip' => $ip, 'script' => $this->script($ip, $private, (int) $router->port)];
    }

    /** @return array{status: string, tunnel_ip: string, last_handshake_at: ?string}|null */
    public function health(int $actorId, int $routerId): ?array
    {
        $this->authorizer->ensure($actorId, 'routers.view', readOnly: true);
        $uuid = DB::connection('tenant')->table('routers')->where('id', $routerId)->value('tunnel_uuid');
        $row = $uuid === null ? null : DB::connection('central')->table('router_tunnels')->where('router_uuid', $uuid)->first();

        return $row === null ? null : ['status' => $row->status, 'tunnel_ip' => $row->tunnel_ip, 'last_handshake_at' => $row->last_handshake_at];
    }

    /** Called by the concentrator when a peer shows a handshake. */
    public function recordHandshake(string $tunnelIp, ?string $at = null): void
    {
        DB::connection('central')->table('router_tunnels')->where('tunnel_ip', $tunnelIp)->update(['status' => 'up', 'last_handshake_at' => $at ?? $this->now(), 'updated_at' => $this->now()]);
    }

    /** Marks tunnels with an old handshake as down. Central job. @return int tunnels marked down */
    public function markStale(): int
    {
        $cut = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->modify('-'.self::STALE_SECONDS.' seconds')->format('Y-m-d H:i:s');

        return DB::connection('central')->table('router_tunnels')->where('status', 'up')->where('last_handshake_at', '<', $cut)->update(['status' => 'down', 'updated_at' => $this->now()]);
    }

    private function nextIp(): string
    {
        $prefix = (string) config('tenancy.concentrator.network_prefix');
        $used = DB::connection('central')->table('router_tunnels')->pluck('tunnel_ip')->map(fn (string $ip): int => (int) explode('.', $ip)[2] * 256 + (int) explode('.', $ip)[3])->all();
        for ($n = 2; $n < 65534; $n++) { // .0.0 is the network and .0.1 the concentrator
            if (! in_array($n, $used, true)) {
                return $prefix.'.'.intdiv($n, 256).'.'.($n % 256);
            }
        }
        throw new PermissionException('The tunnel address plan is full.');
    }

    private function script(string $ip, string $privateKey, int $apiPort): string
    {
        $c = (array) config('tenancy.concentrator');
        [$host, $port] = array_pad(explode(':', (string) $c['endpoint']), 2, '13231');

        return implode("\n", [
            '# ISP SaaS: paste into the router terminal. The private key below is shown only now.',
            '/interface wireguard add name=isp-saas listen-port=13231 private-key="'.$privateKey.'"',
            '/ip address add address='.$ip.'/16 interface=isp-saas comment=isp-saas',
            '/interface wireguard peers add interface=isp-saas public-key="'.($c['public_key'] !== '' ? $c['public_key'] : '<CONCENTRATOR_PUBLIC_KEY: set VPN_CONCENTRATOR_PUBLIC_KEY>').'" endpoint-address='.$host.' endpoint-port='.$port.' allowed-address='.$c['address'].'/32 persistent-keepalive=25s comment=isp-saas',
            '# API is reachable only from our concentrator, over the tunnel',
            '/ip firewall filter add chain=input protocol=tcp dst-port='.$apiPort.' src-address='.$c['address'].' action=accept place-before=0 comment=isp-saas',
            '/ip firewall filter add chain=input protocol=tcp dst-port='.$apiPort.' action=drop place-before=1 comment=isp-saas',
            '# Minimal-privilege API user: PPP secrets, queues, pools and reading. No ssh, winbox, ftp, password or policy.',
            '/user group add name=isp-saas-api policy=api,read,write,!local,!telnet,!ssh,!ftp,!reboot,!policy,!test,!winbox,!password,!web,!sniff,!sensitive,!romon,!rest-api comment=isp-saas',
            '/user add name=<API_USER> group=isp-saas-api password=<API_PASSWORD> comment=isp-saas',
            '',
        ]);
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
