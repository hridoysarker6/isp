<?php

declare(strict_types=1);

namespace App\Domain\Platform;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string $role
 * @property string $status
 * @property string $password
 * @property ?Carbon $last_login_at
 */
final class PlatformUser extends Authenticatable
{
    protected $connection = 'central';

    protected $table = 'platform_users';

    protected $guarded = [];

    /** @var list<string> */
    protected $hidden = ['password', 'remember_token'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['password' => 'hashed', 'last_login_at' => 'datetime'];
    }

    /**
     * @param  iterable<string>|string  $abilities
     * @param  array<mixed>  $arguments
     */
    public function can($abilities, $arguments = []): bool
    {
        return is_string($abilities) && PlatformGate::allows($this->role, $abilities);
    }
}
