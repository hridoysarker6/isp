<?php

declare(strict_types=1);

namespace App\Domain\Operations;

use App\Domain\Platform\PlatformUser;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Process;
use Throwable;

/** Run on the server before real ISPs use it: says in one list what is still set up as on a developer machine. */
final class LiveCheckCommand extends Command
{
    protected $signature = 'live:check';

    protected $description = 'Check that this server is ready for real use';

    private int $failed = 0;

    public function handle(TenantContext $context): int
    {
        $url = (string) config('app.url');
        $this->check('APP_ENV is production', app()->isProduction());
        $this->check('APP_DEBUG is off', ! config('app.debug'));
        $this->check('APP_KEY is set', (string) config('app.key') !== '');
        $this->check('TENANT_MASTER_KEYS is set (keep a copy outside this server)', (string) config('tenancy.master_keys') !== '');
        $this->check('APP_URL uses https', str_starts_with($url, 'https://'));
        $this->check('TENANCY_BASE_DOMAIN and CENTRAL_HOST are real domains', ! str_ends_with((string) config('tenancy.base_domain'), '.test') && ! str_ends_with((string) config('tenancy.central_host'), '.test'));
        $this->check('SESSION_SECURE_COOKIE is on', (bool) config('session.secure'));
        $this->check('Queue is not "sync"', config('queue.default') !== 'sync');
        $this->check('Mail is really sent (MAIL_MAILER is not log or array)', ! in_array(config('mail.default'), ['log', 'array'], true));

        foreach (['openssl', 'pdo_mysql', 'mbstring', 'curl', 'fileinfo', 'zip', 'intl'] as $extension) {
            $this->check("PHP extension {$extension}", extension_loaded($extension));
        }
        $this->check('Front end is built (npm run build) and public/hot is gone', is_file(public_path('build/manifest.json')) && ! is_file(public_path('hot')));
        $this->check('storage/ can be written', is_writable(storage_path('app')) && is_writable(storage_path('logs')));
        $this->check('Central database answers', $this->works(fn () => DB::connection('central')->selectOne('select 1')));
        $this->check('Cache answers', $this->works(fn () => Cache::put('live-check', 1, 10)));
        $this->check('Database user is not root', config('database.connections.central.username') !== 'root');

        $dir = rtrim((string) config('tenancy.mysql_bin_dir'), '/\\');
        $dump = $dir === '' ? 'mysqldump' : $dir.DIRECTORY_SEPARATOR.'mysqldump';
        $this->check('mysqldump runs (needed for the nightly backup)', $this->works(fn () => Process::run([$dump, '--version'])->throw()));

        $beat = (int) Cache::store('central')->get(QueueHeartbeatJob::KEY, 0);
        $this->check('Scheduler and queue worker ran in the last 5 minutes', time() - $beat < 300);

        $weak = [];
        $this->works(function () use ($context, &$weak): void {
            if (PlatformUser::query()->get()->contains(fn (PlatformUser $u): bool => Hash::check('password', (string) $u->password))) {
                $weak[] = 'platform';
            }
            foreach (Tenant::query()->whereNotIn('status', ['provisioning', 'terminated'])->get() as $tenant) {
                $found = $context->run($tenant->toCurrent(), fn (): bool => DB::connection('tenant')->table('users')->pluck('password')->contains(fn ($hash): bool => Hash::check('password', (string) $hash)));
                if ($found) {
                    $weak[] = $tenant->slug;
                }
            }
        });
        $this->check('No account uses the password "password"'.($weak === [] ? '' : ' (found in: '.implode(', ', $weak).')'), $weak === []);

        $this->newLine();
        $this->failed === 0 ? $this->info('Ready.') : $this->error("{$this->failed} thing(s) to fix.");

        return $this->failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function check(string $what, bool $ok): void
    {
        $this->line(($ok ? '<info>  ok  </info>' : '<error> FIX  </error>').' '.$what);
        $this->failed += $ok ? 0 : 1;
    }

    private function works(callable $probe): bool
    {
        try {
            $probe();

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
