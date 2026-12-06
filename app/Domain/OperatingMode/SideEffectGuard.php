<?php

declare(strict_types=1);

namespace App\Domain\OperatingMode;

use App\Domain\Events\CorrelationContext;
use App\Domain\Tenancy\TenantContext;
use Closure;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

/**
 * Every outward action (SMS, payment gateway, router, webhook) goes through here. In shadow mode
 * nothing leaves the system: the action is written to shadow_command_log instead, so a pilot can
 * compare what we *would* have done with what the old software did (docs/07 §৯).
 */
final class SideEffectGuard
{
    public const CHANNELS = ['sms', 'gateway', 'router', 'webhook'];

    public function __construct(
        private readonly TenantContext $context,
        private readonly ClockInterface $clock,
        private readonly CorrelationContext $correlation,
    ) {}

    public function isLive(): bool
    {
        return $this->context->current()->operatingMode === 'live';
    }

    /**
     * @template T
     *
     * @param  array<string, mixed>  $payload
     * @param  Closure(): T  $do
     * @return T|null null when the action was only logged (shadow mode)
     */
    public function run(string $channel, string $action, array $payload, Closure $do): mixed
    {
        if (! in_array($channel, self::CHANNELS, true)) {
            throw new \InvalidArgumentException("Unknown side-effect channel {$channel}.");
        }
        if ($this->isLive()) {
            return $do();
        }

        DB::connection('tenant')->table('shadow_command_log')->insert([
            'channel' => $channel, 'action' => $action, 'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'correlation_id' => $this->correlation->id(),
            'created_at' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        ]);

        return null;
    }
}
