<?php

declare(strict_types=1);

namespace App\Domain\Settings;

use App\Domain\Encryption\TenantCipher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

/**
 * Resolves a setting: most specific scope wins; inside a scope the newest value
 * with effective_from <= the date wins; otherwise the platform default.
 */
final class SettingsResolver
{
    public function __construct(
        private readonly SettingsCatalog $catalog,
        private readonly ClockInterface $clock,
        private readonly TenantCipher $cipher,
    ) {}

    public function get(string $key, ?ScopeContext $context = null, ?CarbonImmutable $on = null): mixed
    {
        $definition = $this->catalog->get($key);
        $context ??= ScopeContext::tenant();
        $date = ($on ?? $this->today())->toDateString();
        $rows = $this->rows($key);

        foreach (ScopeType::cases() as $scope) {
            if (! $definition->allows($scope)) {
                continue;
            }
            $id = $context->idFor($scope);
            if ($id === null) {
                continue;
            }
            $best = null;
            foreach ($rows as $row) {
                if ($row['scope_type'] === $scope->value && $row['scope_id'] === $id && $row['effective_from'] <= $date
                    && ($best === null || $row['effective_from'] > $best['effective_from'])) {
                    $best = $row;
                }
            }
            if ($best !== null) {
                return $this->decode($definition, $best['value']);
            }
        }

        return $definition->default;
    }

    public function bool(string $key, ?ScopeContext $context = null, ?CarbonImmutable $on = null): bool
    {
        return (bool) $this->get($key, $context, $on);
    }

    public function int(string $key, ?ScopeContext $context = null, ?CarbonImmutable $on = null): int
    {
        return (int) $this->get($key, $context, $on);
    }

    public function string(string $key, ?ScopeContext $context = null, ?CarbonImmutable $on = null): string
    {
        return (string) $this->get($key, $context, $on);
    }

    public function forget(string $key): void
    {
        Cache::forget($this->cacheKey($key));
    }

    public function today(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->setTimezone((string) config('app.business_timezone', 'Asia/Dhaka'))->startOfDay();
    }

    /** @return list<array{scope_type: string, scope_id: int, effective_from: string, value: string}> */
    private function rows(string $key): array
    {
        /** @var list<array{scope_type: string, scope_id: int, effective_from: string, value: string}> */
        return Cache::remember($this->cacheKey($key), 3600, fn (): array => DB::connection('tenant')->table('setting_values')
            ->where('key', $key)->get(['scope_type', 'scope_id', 'effective_from', 'value'])
            ->map(fn ($r): array => [
                'scope_type' => (string) $r->scope_type, 'scope_id' => (int) $r->scope_id,
                'effective_from' => substr((string) $r->effective_from, 0, 10), 'value' => (string) $r->value,
            ])->values()->all());
    }

    private function decode(SettingDefinition $definition, string $stored): mixed
    {
        $json = $definition->sensitive ? $this->cipher->decrypt($stored) : $stored;

        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    private function cacheKey(string $key): string
    {
        return 'settings:rows:'.$key;
    }
}
