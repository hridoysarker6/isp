<?php

declare(strict_types=1);

namespace App\Domain\Operations;

use App\Domain\Billing\BillingVerifier;
use App\Domain\Billing\InvoiceService;
use App\Domain\Ledger\LedgerVerifier;
use App\Domain\Network\NetworkCommands;
use App\Domain\Network\OltPoller;
use App\Domain\Network\Reconciler;
use App\Domain\Network\SessionMonitor;
use App\Domain\Payments\Gateways\PaymentIntents;
use App\Domain\Permissions\ApprovalService;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Service\PackageChanges;
use App\Domain\Service\ServiceActions;
use App\Domain\Service\SuspensionSweep;
use App\Domain\Settings\SettingsResolver;
use App\Domain\Sms\Messaging;
use App\Domain\Sms\Reminders;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;

/**
 * Housekeeping that runs once per ISP, in that ISP's context. The scheduler never touches
 * tenant data itself; `tenants:run <task>` fans one job out per ISP (docs/03).
 */
final class TenantTasks
{
    public const NAMES = ['approvals.expire', 'ledger.verify', 'events.prune', 'idempotency.prune', 'network.dispatch', 'network.sessions', 'network.reconcile',
        'billing.invoices', 'billing.latefees', 'billing.recognize', 'sms.deliver', 'sms.reminders',
        'service.due', 'service.expiry', 'service.promises', 'service.resume', 'service.packages', 'payments.intents', 'network.olt'];

    /**
     * What stops while the platform has an ISP suspended: everything that reaches the outside world (SMS, routers, payment
     * gateways) or changes a customer's service. The ISP's own records keep their housekeeping (ledger check, pruning,
     * billing, approvals). Everything resumes on its own once the ISP is opened again.
     */
    public const PAUSED_WHEN_SUSPENDED = ['network.dispatch', 'network.sessions', 'network.reconcile', 'sms.deliver', 'sms.reminders',
        'service.due', 'service.expiry', 'service.promises', 'service.resume', 'service.packages', 'payments.intents', 'network.olt'];

    public function __construct(
        private readonly ApprovalService $approvals,
        private readonly LedgerVerifier $ledger,
        private readonly AuditLogger $audit,
        private readonly SettingsResolver $settings,
        private readonly ClockInterface $clock,
        private readonly NetworkCommands $network,
        private readonly SessionMonitor $sessions,
        private readonly Reconciler $reconciler,
        private readonly InvoiceService $invoices,
        private readonly Messaging $sms,
        private readonly Reminders $reminders,
        private readonly BillingVerifier $billing,
        private readonly SuspensionSweep $sweep,
        private readonly ServiceActions $service,
        private readonly PackageChanges $packages,
        private readonly PaymentIntents $intents,
        private readonly OltPoller $olts,
    ) {}

    /** @return array<string, int> what the task did, for logs and tests */
    public function run(string $task): array
    {
        return match ($task) {
            'approvals.expire' => ['expired' => $this->approvals->expireOverdue()],
            'ledger.verify' => $this->verifyLedger(),
            'events.prune' => $this->pruneEvents(),
            'idempotency.prune' => ['deleted' => DB::connection('tenant')->table('idempotency_keys')->where('expires_at', '<', $this->utc())->delete()],
            'network.dispatch' => $this->network->runDue(),
            'network.sessions' => ['routers' => count($this->sessions->pollAll())],
            'network.olt' => ['olts' => count($this->olts->pollAll())],
            'network.reconcile' => ['routers' => count($this->reconciler->runAll())],
            'billing.invoices' => $this->invoices->generateAll(),
            'billing.latefees' => ['created' => $this->invoices->applyLateFees()],
            'billing.recognize' => ['recognized' => $this->invoices->recognizeRevenue()],
            'sms.deliver' => $this->sms->deliver(),
            'sms.reminders' => $this->reminders->run(),
            'service.due' => ['executed' => $this->sweep->run('due')['executed']],
            'service.expiry' => ['executed' => $this->sweep->run('expiry')['executed']],
            'service.promises' => $this->service->closeExpiredPromises(),
            'service.resume' => ['resumed' => $this->service->resumePaused()],
            'service.packages' => ['applied' => $this->packages->applyScheduled()],
            'payments.intents' => $this->intents->reconcile(),
            default => throw new InvalidArgumentException("Unknown tenant task {$task}."),
        };
    }

    /** @return array<string, int> */
    private function verifyLedger(): array
    {
        $unbalanced = count($this->ledger->unbalancedJournals());
        $mismatch = count($this->ledger->partyBalanceMismatches()) + count($this->billing->problems());
        if ($unbalanced > 0 || $mismatch > 0) {
            // money does not add up: this must reach a human, not sit in a table
            Log::critical('ledger.verify failed', ['unbalanced_journals' => $unbalanced, 'party_balance_mismatches' => $mismatch]);
            $this->audit->record(null, 'ledger.verify', 'denied', reason: 'ledger_invariant_broken', meta: ['unbalanced' => $unbalanced, 'mismatch' => $mismatch]);
        } else {
            $this->audit->record(null, 'ledger.verify', 'allowed');
        }

        return ['unbalanced' => $unbalanced, 'mismatch' => $mismatch];
    }

    /** @return array<string, int> */
    private function pruneEvents(): array
    {
        $cutoff = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))
            ->modify('-'.$this->settings->int('events.retention_days').' days')->format('Y-m-d H:i:s');
        $db = DB::connection('tenant');

        // only events already handed to the queue; pending ones are never dropped
        $events = $db->table('domain_events')->where('status', 'dispatched')->where('dispatched_at', '<', $cutoff)->delete();
        $processed = $db->table('processed_events')->where('processed_at', '<', $cutoff)->delete();

        return ['events' => $events, 'processed' => $processed];
    }

    private function utc(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
