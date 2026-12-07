<?php

declare(strict_types=1);

namespace App\Domain\Platform;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

final class CreatePlatformUserCommand extends Command
{
    protected $signature = 'platform:create-user {email} {name} {role : owner|support|billing|devops} {--password= : leave out to be asked}';

    protected $description = 'Create a staff login for the platform (central) admin';

    public function handle(): int
    {
        $password = (string) ($this->option('password') ?: $this->secret('Password (min 8 characters)'));
        $v = Validator::make(
            ['email' => $this->argument('email'), 'role' => $this->argument('role'), 'password' => $password],
            ['email' => ['required', 'email', 'unique:central.platform_users,email'], 'role' => ['in:'.implode(',', PlatformGate::ROLES)], 'password' => ['required', Password::defaults()]],
        );
        if ($v->fails()) {
            $this->error(implode(' ', $v->errors()->all()));

            return self::FAILURE;
        }
        PlatformUser::query()->create([
            'name' => (string) $this->argument('name'), 'email' => mb_strtolower((string) $this->argument('email')),
            'role' => (string) $this->argument('role'), 'password' => $password, 'status' => 'active',
        ]);
        $this->info('Platform user created.');

        return self::SUCCESS;
    }
}
