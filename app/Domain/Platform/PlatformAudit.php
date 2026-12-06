<?php

declare(strict_types=1);

namespace App\Domain\Platform;

use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

final class PlatformAudit
{
    public function __construct(private readonly ClockInterface $clock) {}

    /** @param array<string, mixed> $meta */
    public function record(?int $platformUserId, string $action, string $result = 'allowed', ?int $tenantId = null, array $meta = [], ?string $ip = null): void
    {
        DB::connection('central')->table('platform_audit_logs')->insert([
            'platform_user_id' => $platformUserId, 'tenant_id' => $tenantId, 'action' => $action, 'result' => $result, 'ip' => $ip,
            'meta' => $meta === [] ? null : json_encode($meta, JSON_THROW_ON_ERROR),
            'created_at' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        ]);
    }
}
