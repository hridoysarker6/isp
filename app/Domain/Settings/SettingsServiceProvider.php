<?php

declare(strict_types=1);

namespace App\Domain\Settings;

use App\Domain\Events\EventCatalog;
use Illuminate\Support\ServiceProvider;

final class SettingsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SettingsCatalog::class, function (): SettingsCatalog {
            $catalog = new SettingsCatalog;
            foreach (CoreSettings::definitions() as $definition) {
                $catalog->register($definition);
            }

            return $catalog;
        });
        $this->app->singleton(SettingsResolver::class);

        $this->app->afterResolving(EventCatalog::class, function (EventCatalog $events): void {
            $events->register('SettingChanged', [
                'key' => 'string', 'scope_type' => 'string', 'scope_id' => 'int', 'effective_from' => 'string',
                'sensitive' => 'bool', 'value' => 'array', 'changed_by' => 'int?',
            ]);
        });
    }
}
