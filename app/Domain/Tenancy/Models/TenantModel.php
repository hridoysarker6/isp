<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Models;

use Illuminate\Database\Eloquent\Model;

/** Base for every model stored in a tenant database. */
abstract class TenantModel extends Model
{
    protected $connection = 'tenant';
}
