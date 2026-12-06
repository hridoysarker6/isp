<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Backup;

use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * One ISP's database as a gzip'd SQL file plus a manifest. Data is encrypted per ISP, so the
 * manifest carries that ISP's wrapped data keys: the pair is what makes a restore usable.
 * The keys stay wrapped by the master key, which is never stored beside the backup (docs/03).
 */
final class TenantBackup
{
    public function __construct(private readonly ClockInterface $clock) {}

    /** @return array{file: string, manifest: string} absolute paths */
    public function backup(Tenant $tenant, string $directory): array
    {
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException("Cannot create {$directory}");
        }
        $stamp = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Ymd-His');
        $base = rtrim($directory, '/\\').DIRECTORY_SEPARATOR."{$tenant->slug}-{$stamp}";
        $sqlFile = $base.'.sql.gz';

        $out = gzopen($sqlFile, 'wb9');
        if ($out === false) {
            throw new RuntimeException("Cannot write {$sqlFile}");
        }
        $this->withDefaultsFile($tenant, function (string $defaults) use ($tenant, $out): void {
            $process = new Process([
                $this->binary('mysqldump'), "--defaults-extra-file={$defaults}", '--single-transaction', '--routines', '--triggers',
                '--no-tablespaces', '--default-character-set=utf8mb4', '--hex-blob', $tenant->db_name,
            ]);
            $process->setTimeout(3600);
            $process->run(function (string $type, string $buffer) use ($out): void {
                if ($type === Process::OUT) {
                    gzwrite($out, $buffer);
                }
            });
            if (! $process->isSuccessful()) {
                throw new RuntimeException('mysqldump failed: '.trim($process->getErrorOutput()));
            }
        });
        gzclose($out);

        $manifest = [
            'format' => 1, 'tenant_uuid' => $tenant->uuid, 'slug' => $tenant->slug, 'taken_at' => $this->clock->now()->format(DATE_ATOM),
            'schema_version' => $tenant->schema_version, 'sql_file' => basename($sqlFile), 'sha256' => hash_file('sha256', $sqlFile), 'bytes' => filesize($sqlFile),
            'data_keys' => DB::connection('central')->table('tenant_data_keys')->where('tenant_id', $tenant->id)->get()->map(fn ($r): array => (array) $r)->all(),
        ];
        $manifestFile = $base.'.manifest.json';
        file_put_contents($manifestFile, json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        return ['file' => $sqlFile, 'manifest' => $manifestFile];
    }

    /** Replaces the ISP's tables with the backup. Refuses another ISP's file or a damaged one. */
    public function restore(Tenant $tenant, string $manifestFile): void
    {
        $manifest = json_decode((string) file_get_contents($manifestFile), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($manifest) || ($manifest['tenant_uuid'] ?? null) !== $tenant->uuid) {
            throw new RuntimeException('This backup belongs to a different ISP.');
        }
        $sqlFile = dirname($manifestFile).DIRECTORY_SEPARATOR.(string) $manifest['sql_file'];
        if (! is_file($sqlFile) || hash_file('sha256', $sqlFile) !== $manifest['sha256']) {
            throw new RuntimeException('The backup file is missing or damaged (checksum mismatch).');
        }

        // keys first: data is unreadable without them, and they are tiny
        foreach ($manifest['data_keys'] as $key) {
            $exists = DB::connection('central')->table('tenant_data_keys')->where('tenant_id', $tenant->id)->where('version', $key['version'])->exists();
            if (! $exists) {
                unset($key['id']);
                $key['tenant_id'] = $tenant->id;
                DB::connection('central')->table('tenant_data_keys')->insert($key);
            }
        }

        $this->withDefaultsFile($tenant, function (string $defaults) use ($tenant, $sqlFile): void {
            $in = gzopen($sqlFile, 'rb');
            if ($in === false) {
                throw new RuntimeException("Cannot read {$sqlFile}");
            }
            $process = new Process([$this->binary('mysql'), "--defaults-extra-file={$defaults}", '--default-character-set=utf8mb4', $tenant->db_name]);
            $process->setTimeout(3600);
            $process->setInput((function () use ($in) {
                while (! gzeof($in)) {
                    yield (string) gzread($in, 1 << 20);
                }
                gzclose($in);
            })());
            $process->run();
            if (! $process->isSuccessful()) {
                throw new RuntimeException('restore failed: '.trim($process->getErrorOutput()));
            }
        });
    }

    /** Credentials go through a private temporary file, never the command line. */
    private function withDefaultsFile(Tenant $tenant, \Closure $use): void
    {
        $file = tempnam(sys_get_temp_dir(), 'isp-my');
        if ($file === false) {
            throw new RuntimeException('Cannot create a temporary file.');
        }
        chmod($file, 0600);
        $esc = fn (string $v): string => '"'.addcslashes($v, "\"\\\n").'"';
        file_put_contents($file, "[client]\nhost={$tenant->db_host}\nport={$tenant->db_port}\nuser={$esc($tenant->db_user)}\npassword={$esc($tenant->db_password)}\n");

        try {
            $use($file);
        } finally {
            @unlink($file);
        }
    }

    private function binary(string $name): string
    {
        $dir = (string) config('tenancy.mysql_bin_dir');
        $exe = PHP_OS_FAMILY === 'Windows' ? "{$name}.exe" : $name;

        return $dir === '' ? $name : rtrim($dir, '/\\').DIRECTORY_SEPARATOR.$exe;
    }
}
