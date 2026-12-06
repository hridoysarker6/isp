<?php

declare(strict_types=1);

namespace App\Domain\Ledger\Models;

use App\Domain\Ledger\LedgerException;
use App\Domain\Tenancy\Models\TenantModel;

class JournalLine extends TenantModel
{
    public $timestamps = false;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LedgerException('Journal lines are append-only.'));
        static::deleting(fn () => throw new LedgerException('Journal lines are append-only.'));
    }
}
