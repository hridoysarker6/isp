<?php

declare(strict_types=1);

namespace App\Domain\Saas;

use App\Domain\Tenancy\Models\CentralModel;

/**
 * @property int $id
 * @property string $code
 * @property array<string, int>|null $limits
 * @property list<string>|null $features
 */
class SaasPlan extends CentralModel
{
    protected $table = 'saas_plans';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['limits' => 'array', 'features' => 'array', 'is_active' => 'boolean'];
    }
}
