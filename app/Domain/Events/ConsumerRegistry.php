<?php

declare(strict_types=1);

namespace App\Domain\Events;

final class ConsumerRegistry
{
    /** @var array<string, EventConsumer> */
    private array $consumers = [];

    public function register(EventConsumer $consumer): void
    {
        $this->consumers[$consumer->name()] = $consumer;
    }

    public function get(string $name): ?EventConsumer
    {
        return $this->consumers[$name] ?? null;
    }

    /** @return list<EventConsumer> */
    public function forEvent(string $eventName): array
    {
        return array_values(array_filter($this->consumers, fn (EventConsumer $c): bool => in_array($eventName, $c->handles(), true)));
    }
}
