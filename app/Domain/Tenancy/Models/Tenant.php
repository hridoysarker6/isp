<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Models;

use App\Domain\Encryption\Casts\CentralEncrypted;
use App\Domain\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $uuid
 * @property string $slug
 * @property string $status
 * @property string $operating_mode
 * @property string $db_host
 * @property int $db_port
 * @property string $db_name
 * @property string $db_user
 * @property string $db_password
 */
class Tenant extends CentralModel
{
    protected $guarded = [];

    protected $hidden = ['db_user', 'db_password'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'db_user' => CentralEncrypted::class,
            'db_password' => CentralEncrypted::class,
            'settings' => 'array',
            'trial_ends_at' => 'datetime',
            'activated_at' => 'datetime',
            'terminated_at' => 'datetime',
        ];
    }

    /** @return HasMany<TenantDomain, $this> */
    public function domains(): HasMany
    {
        return $this->hasMany(TenantDomain::class);
    }

    public function isTerminated(): bool
    {
        return $this->status === 'terminated';
    }

    public function toCurrent(): CurrentTenant
    {
        return new CurrentTenant(
            id: $this->id,
            uuid: $this->uuid,
            slug: $this->slug,
            status: $this->status,
            operatingMode: $this->operating_mode,
            dbHost: $this->db_host,
            dbPort: $this->db_port,
            dbName: $this->db_name,
            dbUser: $this->db_user,
            dbPassword: $this->db_password,
        );
    }
}
