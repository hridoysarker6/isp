<?php

declare(strict_types=1);

namespace App\Domain\Ledger\Models;

use App\Domain\Tenancy\Models\TenantModel;

/**
 * @property int $id
 * @property string $code
 * @property string $type
 * @property string|null $party_type
 */
class LedgerAccount extends TenantModel
{
    protected $guarded = [];

    /** Asset and expense accounts grow with debits; the rest grow with credits. */
    public function isDebitNormal(): bool
    {
        return in_array($this->type, ['asset', 'expense'], true);
    }
}
