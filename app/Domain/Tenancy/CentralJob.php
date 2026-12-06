<?php

declare(strict_types=1);

namespace App\Domain\Tenancy;

/** Marker for queued jobs that run without a tenant. */
interface CentralJob {}
