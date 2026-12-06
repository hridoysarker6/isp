<?php

declare(strict_types=1);

namespace App\Domain\Settings;

use InvalidArgumentException;

final readonly class SettingDefinition
{
    public const TYPES = ['bool', 'int', 'minor', 'string', 'enum', 'json'];

    /**
     * @param  list<ScopeType>  $scopes  scopes where this setting may be overridden (the tenant scope should be listed)
     * @param  list<string>  $options  allowed values for type enum
     */
    public function __construct(
        public string $key,
        public string $type,
        public mixed $default,
        public array $scopes,
        public array $options = [],
        public ?int $min = null,
        public ?int $max = null,
        public bool $sensitive = false,
        public string $description = '',
    ) {
        if (! in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException("Setting {$key}: unknown type {$type}.");
        }
        if ($type === 'enum' && $options === []) {
            throw new InvalidArgumentException("Setting {$key}: enum needs options.");
        }
        $this->assertValid($default);
    }

    public function group(): string
    {
        return explode('.', $this->key)[0];
    }

    public function allows(ScopeType $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }

    public function isValid(mixed $value): bool
    {
        return match ($this->type) {
            'bool' => is_bool($value),
            'int' => is_int($value) && ($this->min === null || $value >= $this->min) && ($this->max === null || $value <= $this->max),
            'minor' => is_int($value) && $value >= ($this->min ?? 0) && ($this->max === null || $value <= $this->max),
            'string' => is_string($value) && ($this->min === null || mb_strlen($value) >= $this->min) && ($this->max === null || mb_strlen($value) <= $this->max),
            'enum' => is_string($value) && in_array($value, $this->options, true),
            'json' => is_array($value),
            default => false,
        };
    }

    public function assertValid(mixed $value): void
    {
        if (! $this->isValid($value)) {
            throw new InvalidSetting("Setting {$this->key}: invalid value for type {$this->type}.");
        }
    }
}
