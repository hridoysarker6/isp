<?php

declare(strict_types=1);

namespace App\Domain\Network\Drivers;

use App\Domain\Network\CommandRejected;
use App\Domain\Network\NetworkDriver;
use App\Domain\Network\ProbeResult;
use App\Domain\Network\RouterTarget;

/** RouterOS API driver. Not yet exercised against a real router: first contact is the pilot's read-only probe. */
final class MikroTikDriver implements NetworkDriver
{
    public const COMMANDS = ['create_secret', 'disable_secret', 'enable_secret', 'remove_secret', 'set_profile', 'disconnect_session', 'ensure_profile', 'ensure_pool', 'create_hotspot_user', 'remove_hotspot_user'];

    public function probe(RouterTarget $router): ProbeResult
    {
        return $this->with($router, function (RouterOsApi $api): ProbeResult {
            $res = $api->command('/system/resource/print')[0] ?? [];
            $id = $api->command('/system/identity/print')[0] ?? [];

            return new ProbeResult($res['version'] ?? 'unknown', $id['name'] ?? 'unknown');
        });
    }

    public function execute(RouterTarget $router, string $command, array $payload): string
    {
        if (! in_array($command, self::COMMANDS, true)) {
            throw new CommandRejected("Unknown command {$command}.");
        }
        if ($command === 'ensure_profile' || $command === 'ensure_pool') {
            return $this->ensure($router, $command, $payload);
        }
        $user = (string) ($payload['username'] ?? '');
        if ($user === '') {
            throw new CommandRejected('username is required.');
        }

        if ($command === 'create_hotspot_user' || $command === 'remove_hotspot_user') {
            return $this->hotspotUser($router, $command, $user, $payload);
        }

        return $this->with($router, function (RouterOsApi $api) use ($command, $user, $payload): string {
            if ($command === 'create_secret') {
                $attrs = ['name' => $user, 'password' => (string) ($payload['password'] ?? ''), 'service' => 'pppoe', 'profile' => (string) ($payload['profile'] ?? 'default')];
                if (($payload['static_ip'] ?? '') !== '') {
                    $attrs['remote-address'] = (string) $payload['static_ip'];
                }
                $api->command('/ppp/secret/add', $attrs);

                return 'secret added';
            }
            if ($command === 'disconnect_session') {
                $n = 0;
                foreach ($api->command('/ppp/active/print', [], ['name' => $user]) as $row) {
                    $api->command('/ppp/active/remove', ['.id' => $row['.id']]);
                    $n++;
                }

                return "{$n} session(s) removed";
            }
            $id = ($api->command('/ppp/secret/print', [], ['name' => $user])[0]['.id'] ?? null) ?? throw new CommandRejected("No PPPoE secret named {$user}.");

            match ($command) {
                'disable_secret' => $api->command('/ppp/secret/set', ['.id' => $id, 'disabled' => 'yes']),
                'enable_secret' => $api->command('/ppp/secret/set', ['.id' => $id, 'disabled' => 'no']),
                'remove_secret' => $api->command('/ppp/secret/remove', ['.id' => $id]),
                'set_profile' => $api->command('/ppp/secret/set', ['.id' => $id, 'profile' => (string) ($payload['profile'] ?? 'default')]),
            };

            return 'done';
        });
    }

    /** @param array<string, mixed> $payload */
    private function hotspotUser(RouterTarget $router, string $command, string $user, array $payload): string
    {
        return $this->with($router, function (RouterOsApi $api) use ($command, $user, $payload): string {
            $id = $api->command('/ip/hotspot/user/print', [], ['name' => $user])[0]['.id'] ?? null;
            if ($command === 'remove_hotspot_user') {
                if ($id !== null) {
                    $api->command('/ip/hotspot/user/remove', ['.id' => $id]);
                }

                return $id === null ? 'already gone' : 'removed';
            }
            if ($id !== null) {
                return 'already there'; // a retry after a lost answer must not fail or reset the voucher
            }
            $attrs = ['name' => $user, 'password' => (string) ($payload['password'] ?? $user), 'profile' => (string) ($payload['profile'] ?? 'default')];
            if ((int) ($payload['uptime_minutes'] ?? 0) > 0) {
                $attrs['limit-uptime'] = (int) $payload['uptime_minutes'] * 60 .'s';
            }
            if ((int) ($payload['data_mb'] ?? 0) > 0) {
                $attrs['limit-bytes-total'] = (string) ((int) $payload['data_mb'] * 1_048_576);
            }
            $api->command('/ip/hotspot/user/add', $attrs);

            return 'hotspot user added';
        });
    }

    /** @param array<string, mixed> $payload */
    private function ensure(RouterTarget $router, string $command, array $payload): string
    {
        $name = (string) ($payload['name'] ?? '');
        if ($name === '') {
            throw new CommandRejected('name is required.');
        }

        return $this->with($router, function (RouterOsApi $api) use ($command, $name, $payload): string {
            $path = $command === 'ensure_pool' ? '/ip/pool' : '/ppp/profile';
            $attrs = $command === 'ensure_pool'
                ? ['name' => $name, 'ranges' => (string) ($payload['range'] ?? '')]
                : array_filter(['name' => $name, 'rate-limit' => (string) ($payload['rate_limit'] ?? ''), 'remote-address' => (string) ($payload['pool'] ?? '')], fn (string $v): bool => $v !== '');
            $id = $api->command("{$path}/print", [], ['name' => $name])[0]['.id'] ?? null;
            if ($id === null) {
                $api->command("{$path}/add", $attrs);

                return 'added';
            }
            unset($attrs['name']);
            $api->command("{$path}/set", ['.id' => $id] + $attrs);

            return 'updated';
        });
    }

    public function secrets(RouterTarget $router): array
    {
        return $this->with($router, function (RouterOsApi $api): array {
            $out = [];
            foreach ($api->command('/ppp/secret/print') as $r) {
                $out[] = ['name' => $r['name'] ?? '', 'profile' => $r['profile'] ?? 'default', 'disabled' => ($r['disabled'] ?? 'false') === 'true', 'password' => $r['password'] ?? null];
            }

            return $out;
        });
    }

    public function profiles(RouterTarget $router): array
    {
        return $this->with($router, function (RouterOsApi $api): array {
            $out = [];
            foreach ($api->command('/ppp/profile/print') as $r) {
                $out[] = ['name' => $r['name'] ?? '', 'rate_limit' => $r['rate-limit'] ?? null, 'pool' => $r['remote-address'] ?? null];
            }

            return $out;
        });
    }

    public function pools(RouterTarget $router): array
    {
        return $this->with($router, function (RouterOsApi $api): array {
            $out = [];
            foreach ($api->command('/ip/pool/print') as $r) {
                $out[] = ['name' => $r['name'] ?? '', 'range' => $r['ranges'] ?? ''];
            }

            return $out;
        });
    }

    public function activeSessions(RouterTarget $router): array
    {
        return $this->with($router, function (RouterOsApi $api): array {
            $out = [];
            foreach ($api->command('/ppp/active/print') as $r) {
                $out[] = ['session_id' => $r['.id'] ?? '', 'username' => $r['name'] ?? '', 'ip' => $r['address'] ?? null, 'mac' => $r['caller-id'] ?? null, 'uptime_sec' => self::uptime($r['uptime'] ?? '')];
            }

            return $out;
        });
    }

    /** "1d2h3m4s" or "2h3m" to seconds. */
    public static function uptime(string $v): int
    {
        preg_match_all('/(\d+)([wdhms])/', $v, $m, PREG_SET_ORDER);
        $unit = ['w' => 604800, 'd' => 86400, 'h' => 3600, 'm' => 60, 's' => 1];

        return array_sum(array_map(fn (array $x): int => (int) $x[1] * $unit[$x[2]], $m));
    }

    /**
     * @template T
     *
     * @param  \Closure(RouterOsApi): T  $fn
     * @return T
     */
    private function with(RouterTarget $router, \Closure $fn): mixed
    {
        $api = new RouterOsApi($router->host, $router->port, $router->useSsl);
        $api->connect($router->user, $router->password);
        try {
            return $fn($api);
        } finally {
            $api->close();
        }
    }
}
