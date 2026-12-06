<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Models;

use Illuminate\Database\Eloquent\Model;

abstract class CentralModel extends Model
{
    protected $connection = 'central';
}
