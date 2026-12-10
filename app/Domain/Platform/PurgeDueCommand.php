<?php

declare(strict_types=1);

namespace App\Domain\Platform;

use Illuminate\Console\Command;

/** Lists closed accounts whose retention is over. Deliberately report-only: deleting is a person's decision, made on the ISP's page. */
final class PurgeDueCommand extends Command
{
    protected $signature = 'tenants:purge-due';

    protected $description = 'List closed ISPs whose data may now be deleted (does not delete anything)';

    public function handle(TenantPurge $purge): int
    {
        $due = $purge->due();
        foreach ($due as $t) {
            $this->line("{$t->slug}: closed {$t->getAttribute('terminated_at')}, may be deleted");
        }
        $this->info(count($due).' account(s) ready for deletion (retention '.$purge->retentionDays().' days)');

        return self::SUCCESS;
    }
}
