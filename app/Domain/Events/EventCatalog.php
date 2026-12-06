<?php

declare(strict_types=1);

namespace App\Domain\Events;

use InvalidArgumentException;

/**
 * Event name -> version and payload schema (docs/14 §8.3). Modules register the
 * events they own; publishing an unregistered event is an error.
 */
final class EventCatalog
{
    private const FORBIDDEN_KEYS = ['password', 'secret', 'token', 'nid', 'pin', 'otp', 'api_key', 'private_key'];

    /** @var array<string, array{version: int, schema: array<string, string>}> */
    private array $events = [];

    /**
     * @param  array<string, string>  $schema  payload key => type: int|string|bool|array|float? no: int|string|bool|array, suffix "?" = nullable
     */
    public function register(string $name, array $schema, int $version = 1): void
    {
        foreach (array_keys($schema) as $key) {
            $this->assertKeyAllowed((string) $key);
        }
        $this->events[$name] = ['version' => $version, 'schema' => $schema];
    }

    public function has(string $name): bool
    {
        return isset($this->events[$name]);
    }

    public function version(string $name): int
    {
        return ($this->events[$name] ?? throw new InvalidArgumentException("Event '{$name}' is not in the catalog."))['version'];
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_keys($this->events);
    }

    /** @param  array<string, mixed>  $payload */
    public function validate(string $name, array $payload): void
    {
        $schema = ($this->events[$name] ?? throw new InvalidArgumentException("Event '{$name}' is not in the catalog."))['schema'];

        foreach ($schema as $key => $type) {
            $nullable = str_ends_with($type, '?');
            $base = rtrim($type, '?');
            if (! array_key_exists($key, $payload)) {
                throw new InvalidArgumentException("Event {$name}: payload key '{$key}' is missing.");
            }
            $value = $payload[$key];
            if ($value === null && $nullable) {
                continue;
            }
            $ok = match ($base) {
                'int' => is_int($value),
                'string' => is_string($value),
                'bool' => is_bool($value),
                'array' => is_array($value),
                default => throw new InvalidArgumentException("Event {$name}: unknown schema type '{$type}'."),
            };
            if (! $ok) {
                throw new InvalidArgumentException("Event {$name}: payload key '{$key}' must be {$type}.");
            }
        }

        $this->assertNoSecrets($payload);
    }

    /** @param  array<mixed>  $payload */
    private function assertNoSecrets(array $payload): void
    {
        foreach ($payload as $key => $value) {
            if (is_string($key)) {
                $this->assertKeyAllowed($key);
            }
            if (is_array($value)) {
                $this->assertNoSecrets($value);
            }
        }
    }

    private function assertKeyAllowed(string $key): void
    {
        $lower = strtolower($key);
        foreach (self::FORBIDDEN_KEYS as $bad) {
            if (str_contains($lower, $bad)) {
                throw new InvalidArgumentException("Event payload key '{$key}' looks sensitive and is not allowed.");
            }
        }
    }
}
