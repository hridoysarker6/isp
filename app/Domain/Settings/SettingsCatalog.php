<?php

declare(strict_types=1);

namespace App\Domain\Settings;

use InvalidArgumentException;

/** All known settings. Definitions live in code (reviewed in PRs); values live in the tenant DB. */
final class SettingsCatalog
{
    /** @var array<string, SettingDefinition> */
    private array $definitions = [];

    public function register(SettingDefinition $definition): void
    {
        $this->definitions[$definition->key] = $definition;
    }

    public function get(string $key): SettingDefinition
    {
        return $this->definitions[$key] ?? throw new InvalidArgumentException("Unknown setting '{$key}'.");
    }

    public function has(string $key): bool
    {
        return isset($this->definitions[$key]);
    }

    /** @return array<string, SettingDefinition> */
    public function all(): array
    {
        return $this->definitions;
    }
}
