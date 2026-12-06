<?php

declare(strict_types=1);

namespace App\Domain\Settings;

/** The entities a lookup is about, e.g. a connection plus its customer, package and reseller. */
final readonly class ScopeContext
{
    /** @param  array<string, int>  $ids  ScopeType value => id */
    private function __construct(private array $ids) {}

    public static function tenant(): self
    {
        return new self([]);
    }

    public function with(ScopeType $scope, ?int $id): self
    {
        if ($id === null) {
            return $this;
        }

        return new self([...$this->ids, $scope->value => $id]);
    }

    public function idFor(ScopeType $scope): ?int
    {
        if ($scope === ScopeType::Tenant) {
            return ScopeType::TENANT_ID;
        }

        return $this->ids[$scope->value] ?? null;
    }
}
