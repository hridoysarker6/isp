<?php

declare(strict_types=1);

namespace App\Domain\Settings;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** JSON export/import of tenant configuration (docs/09 §1 #9). Sensitive values are never exported. */
final class SettingsPortability
{
    public function __construct(private readonly SettingsCatalog $catalog, private readonly SettingsService $service) {}

    /** @return array{format: int, settings: list<array{key: string, scope_type: string, scope_id: int, value: mixed, effective_from: string}>} */
    public function export(): array
    {
        $out = [];
        foreach (DB::connection('tenant')->table('setting_values')->orderBy('key')->orderBy('effective_from')->get() as $row) {
            if (! $this->catalog->has($row->key) || $this->catalog->get($row->key)->sensitive) {
                continue;
            }
            $out[] = [
                'key' => $row->key, 'scope_type' => $row->scope_type, 'scope_id' => (int) $row->scope_id,
                'value' => json_decode((string) $row->value, true), 'effective_from' => substr((string) $row->effective_from, 0, 10),
            ];
        }

        return ['format' => 1, 'settings' => $out];
    }

    /**
     * All-or-nothing: every entry is validated before any is written.
     *
     * @param  array{format?: int, settings?: list<array<string, mixed>>}  $data
     */
    public function import(array $data, ?int $changedBy = null): int
    {
        $entries = $data['settings'] ?? [];
        foreach ($entries as $e) {
            $def = $this->catalog->get((string) $e['key']);
            $scope = ScopeType::from((string) $e['scope_type']);
            if (! $def->allows($scope) || $def->sensitive) {
                throw new InvalidSetting("Cannot import {$def->key} at {$scope->value}.");
            }
            $def->assertValid($e['value']);
        }

        DB::connection('tenant')->transaction(function () use ($entries, $changedBy): void {
            foreach ($entries as $e) {
                $this->service->set(
                    (string) $e['key'], ScopeType::from((string) $e['scope_type']), (int) $e['scope_id'], $e['value'],
                    CarbonImmutable::parse((string) $e['effective_from']), $changedBy, allowBackdate: true,
                );
            }
        });

        return count($entries);
    }
}
