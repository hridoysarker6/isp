<?php

declare(strict_types=1);

namespace App\Domain\Settings;

use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use App\Domain\Permissions\PermissionResolver;

/** The settings screen: list what can be changed, change it, apply an onboarding preset. Every change is audited. */
final class SettingsAdmin
{
    /** Which permission guards which group of settings. */
    private const GROUP_PERMISSION = [
        'billing' => 'settings.billing', 'validity' => 'settings.billing', 'tax' => 'settings.billing', 'accounting' => 'settings.billing',
        'recharge' => 'settings.billing', 'payment' => 'settings.payments', 'sms' => 'sms.templates.edit', 'suspend' => 'settings.suspension', 'reactivate' => 'settings.suspension', 'promise' => 'settings.suspension', 'pause' => 'settings.suspension', 'package_change' => 'settings.billing',
        'branding' => 'settings.ui_branding', 'ui' => 'settings.ui_branding',
        'security' => 'settings.security', 'api' => 'settings.security', 'events' => 'settings.security',
    ];

    public function __construct(
        private readonly SettingsCatalog $catalog,
        private readonly SettingsResolver $resolver,
        private readonly SettingsService $service,
        private readonly SettingsPresets $presets,
        private readonly Authorizer $authorizer,
        private readonly PermissionResolver $resolverOfRights,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array<int, array{group: string, editable: bool, items: array<int, array<string, mixed>>}> */
    public function overview(int $actorId): array
    {
        $groups = [];
        foreach ($this->catalog->all() as $d) {
            if (! $d->allows(ScopeType::Tenant)) {
                continue;
            }
            $groups[$d->group()][] = [
                'key' => $d->key, 'type' => $d->type, 'options' => $d->options, 'min' => $d->min, 'max' => $d->max,
                'sensitive' => $d->sensitive, 'value' => $d->sensitive ? null : $this->resolver->get($d->key), 'default' => $d->sensitive ? null : $d->default,
            ];
        }
        $out = [];
        foreach ($groups as $g => $items) {
            $permission = self::GROUP_PERMISSION[$g] ?? 'settings.billing';
            $out[] = ['group' => (string) $g, 'editable' => $this->resolverOfRights->check($actorId, $permission)->allowed(), 'items' => $items];
        }

        return $out;
    }

    public function change(int $actorId, string $key, mixed $value): void
    {
        $definition = $this->catalog->has($key) ? $this->catalog->get($key) : throw new PermissionException("Unknown setting {$key}.");
        $this->authorizer->ensure($actorId, self::GROUP_PERMISSION[$definition->group()] ?? 'settings.billing');
        if ($definition->type === 'bool' && is_string($value)) {
            $value = $value === '1' || $value === 'true';
        }
        if (in_array($definition->type, ['int', 'minor'], true) && is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            $value = (int) $value;
        }
        try {
            $this->service->set($key, ScopeType::Tenant, ScopeType::TENANT_ID, $value, null, $actorId);
        } catch (InvalidSetting $e) {
            throw new PermissionException($e->getMessage());
        }
        $this->audit->record($actorId, 'setting.changed', 'allowed', 'setting', null, meta: ['key' => $key]);
    }

    /** @return list<string> */
    public function presetNames(): array
    {
        return $this->presets->names();
    }

    public function applyPreset(int $actorId, string $preset): void
    {
        $this->authorizer->ensure($actorId, 'settings.billing');
        if (! in_array($preset, $this->presets->names(), true)) {
            throw new PermissionException("Unknown preset {$preset}.");
        }
        $this->presets->apply($preset, $actorId);
        $this->audit->record($actorId, 'setting.preset_applied', 'allowed', 'setting', null, meta: ['preset' => $preset]);
    }
}
