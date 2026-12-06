<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Applications;

use App\Domain\Tenancy\Models\CentralModel;

/**
 * @property int $id
 * @property string $uuid
 * @property string $isp_name
 * @property string $slug
 * @property string $owner_name
 * @property string $owner_phone
 * @property string $owner_email
 * @property string $password_hash
 * @property string $status
 * @property ?string $reject_reason
 * @property ?int $tenant_id
 */
class TenantApplication extends CentralModel
{
    protected $table = 'tenant_applications';

    protected $guarded = [];

    protected $hidden = ['password_hash', 'email_token_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['email_verified_at' => 'datetime', 'reviewed_at' => 'datetime'];
    }
}
