<?php

declare(strict_types=1);

namespace Tests\Isolation\Fixtures;

use App\Domain\Tenancy\Models\TenantModel;

class IsoNote extends TenantModel
{
    protected $table = 'notes';

    public $timestamps = false;

    protected $guarded = [];
}
