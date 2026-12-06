<?php

declare(strict_types=1);

namespace App\Domain\Permissions;

/** The record a permission check is about; carries what scopes compare against. */
final readonly class Subject
{
    /** @param list<int> $resellerPath ids from the record's reseller up to the root */
    public function __construct(
        public ?int $branchId = null,
        public ?int $zoneId = null,
        public ?int $popId = null,
        public array $resellerPath = [],
        public ?int $createdBy = null,
        public ?int $assignedTo = null,
    ) {}
}
