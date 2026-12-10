<?php

declare(strict_types=1);

namespace App\Domain\Encryption;

use App\Domain\Settings\SettingsCatalog;
use App\Domain\Settings\SettingsResolver;
use Illuminate\Support\ServiceProvider;

final class EncryptionServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(MasterKeys::class, function (): MasterKeys {
            $keys = [];
            foreach (explode(',', (string) config('tenancy.master_keys')) as $pair) {
                if (str_contains($pair, ':')) {
                    [$id, $b64] = explode(':', trim($pair), 2);
                    $raw = base64_decode($b64, true);
                    if ($raw === false) {
                        throw new EncryptionException("Master key {$id} is not valid base64.");
                    }
                    $keys[$id] = $raw;
                }
            }
            if ($keys === []) {
                if ($this->app->isProduction()) {
                    throw new EncryptionException('TENANT_MASTER_KEYS is not set.');
                }
                // development and tests only: derive from APP_KEY so a fresh checkout works
                $keys['dev'] = hash('sha256', 'tenant-master|'.config('app.key'), true);
            }

            return new MasterKeys($keys, (string) (config('tenancy.active_master_key') ?: array_key_first($keys)));
        });
        foreach ([DataKeyService::class, TenantCipher::class, EncryptedColumns::class, KeyRotator::class] as $class) {
            $this->app->singleton($class);
        }
    }

    public function boot(): void
    {
        $this->commands([RotateKeyCommand::class]);

        $this->app->afterResolving(EncryptedColumns::class, function (EncryptedColumns $columns): void {
            foreach ([
                'customers' => ['nid_no_encrypted'], 'connections' => ['pppoe_password_encrypted'],
                'routers' => ['api_user_encrypted', 'api_password_encrypted'], 'router_snapshots' => ['content'],
                'gateway_accounts' => ['credentials_encrypted', 'webhook_token_encrypted'], 'money_accounts' => ['identifier_encrypted'],
                'sms_gateway' => ['config_encrypted'],
            ] as $table => $encrypted) {
                foreach ($encrypted as $column) {
                    $columns->register($table, ['id'], $column);
                }
            }
            $columns->register('setting_values', ['key', 'scope_type', 'scope_id', 'effective_from'], 'value', function (): void {
                $resolver = $this->app->make(SettingsResolver::class);
                foreach (array_keys($this->app->make(SettingsCatalog::class)->all()) as $key) {
                    $resolver->forget($key);
                }
            });
        });
    }
}
