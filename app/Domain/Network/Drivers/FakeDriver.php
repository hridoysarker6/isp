<?php

declare(strict_types=1);

namespace App\Domain\Network\Drivers;

use App\Domain\Network\CommandRejected;
use App\Domain\Network\NetworkDriver;
use App\Domain\Network\ProbeResult;
use App\Domain\Network\RouterTarget;
use App\Domain\Network\RouterUnreachable;

/** In-memory router for tests and demos: records every command, and can be told to go down or refuse. */
final class FakeDriver implements NetworkDriver
{
    /** @var list<array{router: int, command: string, payload: array<string, mixed>}> */
    public array $executed = [];

    /** @var array<int, bool> router id => down */
    private array $down = [];

    /** @var list<string> */
    private array $refuse = [];

    /** @var list<array{session_id: string, username: string, ip: ?string, mac: ?string, uptime_sec: int}> */
    public array $sessions = [];

    /** @var array<int, array<string, array{name: string, profile: string, disabled: bool, password: ?string}>> router id => name => secret */
    public array $secrets = [];

    /** @var array<int, array<string, array{name: string, rate_limit: ?string, pool: ?string}>> */
    public array $profiles = [];

    /** @var array<int, array<string, array{name: string, range: string}>> */
    public array $pools = [];

    public function takeDown(int $routerId, bool $down = true): void
    {
        $this->down[$routerId] = $down;
    }

    public function refuse(string $command): void
    {
        $this->refuse[] = $command;
    }

    public function probe(RouterTarget $router): ProbeResult
    {
        $this->assertUp($router);

        return new ProbeResult('7.15 (fake)', 'fake-'.$router->id);
    }

    public function execute(RouterTarget $router, string $command, array $payload): string
    {
        $this->assertUp($router);
        if (in_array($command, $this->refuse, true)) {
            throw new CommandRejected("no such item ({$command})");
        }
        $this->executed[] = ['router' => $router->id, 'command' => $command, 'payload' => $payload];
        $id = $router->id;
        $name = (string) ($payload['username'] ?? $payload['name'] ?? '');
        match ($command) {
            'create_secret' => $this->secrets[$id][$name] = ['name' => $name, 'profile' => (string) ($payload['profile'] ?? 'default'), 'disabled' => false, 'password' => $payload['password'] ?? null],
            'disable_secret' => isset($this->secrets[$id][$name]) ? $this->secrets[$id][$name]['disabled'] = true : null,
            'enable_secret' => isset($this->secrets[$id][$name]) ? $this->secrets[$id][$name]['disabled'] = false : null,
            'remove_secret' => $this->secrets[$id] = array_diff_key($this->secrets[$id] ?? [], [$name => 1]),
            'set_profile' => isset($this->secrets[$id][$name]) ? $this->secrets[$id][$name]['profile'] = (string) ($payload['profile'] ?? 'default') : null,
            'ensure_profile' => $this->profiles[$id][$name] = ['name' => $name, 'rate_limit' => $payload['rate_limit'] ?? null, 'pool' => $payload['pool'] ?? null],
            'ensure_pool' => $this->pools[$id][$name] = ['name' => $name, 'range' => (string) ($payload['range'] ?? '')],
            default => null,
        };

        return 'ok';
    }

    public function activeSessions(RouterTarget $router): array
    {
        $this->assertUp($router);

        return $this->sessions;
    }

    public function secrets(RouterTarget $router): array
    {
        $this->assertUp($router);

        return array_values($this->secrets[$router->id] ?? []);
    }

    public function profiles(RouterTarget $router): array
    {
        $this->assertUp($router);

        return array_values($this->profiles[$router->id] ?? []);
    }

    public function pools(RouterTarget $router): array
    {
        $this->assertUp($router);

        return array_values($this->pools[$router->id] ?? []);
    }

    private function assertUp(RouterTarget $router): void
    {
        if ($this->down[$router->id] ?? false) {
            throw new RouterUnreachable('connection timed out (fake)');
        }
    }
}
