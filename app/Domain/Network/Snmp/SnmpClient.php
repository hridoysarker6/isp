<?php

declare(strict_types=1);

namespace App\Domain\Network\Snmp;

/** Reads a table from a device. Read-only by design: there is no set operation anywhere in this code. */
interface SnmpClient
{
    /**
     * Every value under $baseOid, keyed by what follows it (the "index"), e.g. ['1.2' => 1, '1.3' => 2].
     *
     * @return array<string, int|string>
     *
     * @throws SnmpException when the device does not answer or refuses
     */
    public function walk(string $host, int $port, string $community, string $baseOid): array;
}
