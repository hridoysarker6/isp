<?php

declare(strict_types=1);

namespace App\Domain\Ledger\Models;

use App\Domain\Ledger\LedgerException;
use App\Domain\Tenancy\Models\TenantModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Append-only. Mistakes are fixed with a reversal journal, never an update.
 *
 * @property int $id
 * @property string $idempotency_key
 * @property string $payload_hash
 */
class Journal extends TenantModel
{
    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['posted_at' => 'datetime', 'business_date' => 'date'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LedgerException('Journals are append-only.'));
        static::deleting(fn () => throw new LedgerException('Journals are append-only.'));
    }

    /** @return HasMany<JournalLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class);
    }
}
