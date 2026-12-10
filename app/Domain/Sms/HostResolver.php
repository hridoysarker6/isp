<?php

declare(strict_types=1);

namespace App\Domain\Sms;

/**
 * Turns the provider's host name into an address we are willing to call. An ISP types this address, so anything that
 * points back into our own server or network is refused. Not final: tests replace the DNS look-up.
 */
class HostResolver
{
    public function publicIp(string $host): ?string
    {
        $host = trim($host, '[]');
        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : $this->lookup($host);
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
                return null;
            }
        }

        return $ips[0] ?? null;
    }

    /** @return list<string> */
    protected function lookup(string $host): array
    {
        return gethostbynamel($host) ?: [];
    }
}
