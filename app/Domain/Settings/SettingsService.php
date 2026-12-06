<?php

declare(strict_types=1);

namespace App\Domain\Settings;

use App\Domain\Encryption\TenantCipher;
use App\Domain\Events\Dto\EventData;
use App\Domain\Events\EventPublisher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class SettingsService
{
    public function __construct(
        private readonly SettingsCatalog $catalog,
        private readonly SettingsResolver $resolver,
        private readonly EventPublisher $events,
        private readonly TenantCipher $cipher,
    ) {}

    /**
     * Sets a value from $effectiveFrom (default today). Values are history: a new
     * date adds a row; the same date replaces that row. Past dates are refused
     * unless $allowBackdate (migration), so old invoices stay explainable.
     */
    public function set(
        string $key,
        ScopeType $scope,
        int $scopeId,
        mixed $value,
        ?CarbonImmutable $effectiveFrom = null,
        ?int $changedBy = null,
        bool $allowBackdate = false,
    ): void {
        $definition = $this->catalog->get($key);
        if (! $definition->allows($scope)) {
            throw new InvalidSetting("Setting {$key} cannot be set at scope {$scope->value}.");
        }
        if ($scope === ScopeType::Tenant && $scopeId !== ScopeType::TENANT_ID) {
            throw new InvalidSetting('The tenant scope uses scope id 0.');
        }
        $definition->assertValid($value);

        $today = $this->resolver->today();
        $from = ($effectiveFrom ?? $today)->startOfDay();
        if (! $allowBackdate && $from->lessThan($today)) {
            throw new InvalidSetting("Setting {$key}: effective date {$from->toDateString()} is in the past.");
        }

        $json = json_encode($value, JSON_THROW_ON_ERROR);
        $stored = $definition->sensitive ? $this->cipher->encrypt($json) : $json;

        DB::connection('tenant')->transaction(function () use ($key, $scope, $scopeId, $from, $stored, $changedBy, $definition, $value): void {
            $now = now()->utc();
            DB::connection('tenant')->table('setting_values')->upsert(
                [['key' => $key, 'scope_type' => $scope->value, 'scope_id' => $scopeId, 'effective_from' => $from->toDateString(),
                    'value' => $stored, 'created_by' => $changedBy, 'created_at' => $now]],
                ['key', 'scope_type', 'scope_id', 'effective_from'],
                ['value', 'created_by', 'created_at'],
            );

            $this->events->publish(new EventData(
                'SettingChanged', 'setting', abs(crc32($key)), [
                    'key' => $key, 'scope_type' => $scope->value, 'scope_id' => $scopeId,
                    'effective_from' => $from->toDateString(), 'sensitive' => $definition->sensitive,
                    'value' => $definition->sensitive ? [] : ['v' => $value],
                    'changed_by' => $changedBy,
                ], 'user', $changedBy === null ? null : (string) $changedBy,
            ));
        });

        $this->resolver->forget($key);
    }

    /** What a lookup returns today and at a future date, before changing anything. */
    public function preview(string $key, ScopeContext $context, CarbonImmutable $on): mixed
    {
        return $this->resolver->get($key, $context, $on);
    }
}
