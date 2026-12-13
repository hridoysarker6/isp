<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Provisioning;

use App\Domain\Tenancy\Applications\ApplicationService;
use App\Rules\BangladeshMobile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

/** For support and local work: makes an ISP without the registration form. Same registrar, same steps. */
final class CreateTenantCommand extends Command
{
    protected $signature = 'tenant:create {name : ISP name} {slug : subdomain, e.g. acme gives acme.isp.test} {email : owner login} {--owner-name= : defaults to the ISP name} {--phone= : owner mobile number, used to sign in} {--password= : leave out to be asked}';

    protected $description = 'Create a new ISP (database, domain, owner) without the registration form';

    public function handle(ApplicationService $applications, TenantRegistrar $registrar): int
    {
        $password = (string) ($this->option('password') ?: $this->secret('Owner password (min 8 characters)'));
        $v = Validator::make(['phone' => $this->option('phone'), 'email' => $this->argument('email'), 'password' => $password], ['phone' => ['required', new BangladeshMobile], 'email' => ['required', 'email'], 'password' => ['required', Password::defaults()]]);
        if ($v->fails()) {
            $this->error(implode(' ', $v->errors()->all()));

            return self::FAILURE;
        }
        $slug = mb_strtolower((string) $this->argument('slug'));
        if (($problem = $applications->slugProblem($slug)) !== null) {
            $this->error("Slug \"{$slug}\" cannot be used: {$problem}.");

            return self::FAILURE;
        }
        $name = (string) $this->argument('name');
        $registrar->register($name, $slug, new ProvisioningInput((string) ($this->option('owner-name') ?: $name), mb_strtolower((string) $this->argument('email')), Hash::make($password), (string) $this->option('phone')));
        $this->info("Provisioning {$slug}.".config('tenancy.base_domain').' has been queued; a queue worker must be running.');

        return self::SUCCESS;
    }
}
