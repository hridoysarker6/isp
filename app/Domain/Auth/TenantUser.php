<?php

declare(strict_types=1);

namespace App\Domain\Auth;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Carbon;

/**
 * A staff login of one ISP. Lives in the tenant database, so a user can never exist
 * outside (or across) tenants; there is no central user table.
 *
 * @property int $id
 * @property string $name
 * @property ?string $email
 * @property ?string $phone
 * @property string $password
 * @property string $status
 * @property bool $must_change_password
 * @property ?Carbon $last_active_at
 */
final class TenantUser extends Authenticatable
{
    protected $connection = 'tenant';

    protected $table = 'users';

    /** @var list<string> */
    protected $fillable = ['name', 'email', 'phone'];

    /** @var list<string> */
    protected $hidden = ['password', 'remember_token'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'must_change_password' => 'boolean',
            'last_login_at' => 'datetime',
            'last_active_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }
}
