<?php

declare(strict_types=1);

namespace App\Domain\Network;

/**
 * The only way anything talks to a router. Business code never calls this directly: it queues a
 * network_command, and the runner hands it here (docs/03, docs/16).
 */
interface NetworkDriver
{
    /** @throws RouterUnreachable */
    public function probe(RouterTarget $router): ProbeResult;

    /**
     * @param  array<string, mixed>  $payload
     * @return string short router response, for the attempt log
     *
     * @throws RouterUnreachable when the router cannot be reached (counts against the circuit breaker)
     * @throws CommandRejected when the router answered but refused (a retry will not help)
     */
    public function execute(RouterTarget $router, string $command, array $payload): string;

    /**
     * @return list<array{session_id: string, username: string, ip: ?string, mac: ?string, uptime_sec: int}>
     *
     * @throws RouterUnreachable
     */
    public function activeSessions(RouterTarget $router): array;

    /**
     * Read-only: every PPPoE secret the router holds.
     *
     * @return list<array{name: string, profile: string, disabled: bool, password: ?string}>
     *
     * @throws RouterUnreachable
     */
    public function secrets(RouterTarget $router): array;

    /**
     * @return list<array{name: string, rate_limit: ?string, pool: ?string}>
     *
     * @throws RouterUnreachable
     */
    public function profiles(RouterTarget $router): array;

    /**
     * @return list<array{name: string, range: string}>
     *
     * @throws RouterUnreachable
     */
    public function pools(RouterTarget $router): array;
}
