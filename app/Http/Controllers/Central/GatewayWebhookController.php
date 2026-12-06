<?php

declare(strict_types=1);

namespace App\Http\Controllers\Central;

use App\Domain\Payments\Gateways\GatewayAdapters;
use App\Domain\Payments\Gateways\GatewayCatalog;
use App\Domain\Payments\Gateways\PaymentIntents;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Where a payment provider tells us "this customer paid". One address for every ISP; the secret part of it says which.
 * The request is written down first, exactly as it came. Then we ask the provider, in the ISP's own context, what
 * really happened: what the request says is never taken as the answer (docs/11 §৬).
 */
final class GatewayWebhookController extends Controller
{
    public function __construct(
        private readonly GatewayAdapters $adapters,
        private readonly TenantContext $context,
        private readonly ClockInterface $clock,
    ) {}

    public function __invoke(Request $request, string $provider, string $token): Response
    {
        abort_unless(GatewayCatalog::exists($provider), 404);
        $central = DB::connection('central');
        $route = $central->table('gateway_webhook_routes')->where('provider', $provider)->where('token_hash', hash('sha256', $token))->first();
        abort_if($route === null, 404); // a wrong address says nothing about which ISPs exist

        $event = $this->adapters->for($provider)->event($request);
        $body = mb_substr((string) json_encode($request->all(), JSON_UNESCAPED_UNICODE), 0, 60000);
        $eventId = $event['event_id'] ?? 'raw-'.sha1($request->getContent().$body);

        try {
            $id = (int) $central->table('gateway_webhook_inbox')->insertGetId([
                'provider' => $provider, 'event_id' => mb_substr($eventId, 0, 120), 'tenant_id' => $route->tenant_id, 'payload' => $body,
                'status' => $event === null ? 'ignored' : 'received', 'created_at' => $this->now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return response('OK', 200); // the same event again: nothing more to do
        }
        if ($event === null) {
            return response('OK', 200);
        }

        try {
            $tenant = Tenant::query()->whereKey($route->tenant_id)->firstOrFail();
            $this->context->run($tenant->toCurrent(), fn () => app(PaymentIntents::class)->process($event['merchant_ref'], $event['hint']));
            $central->table('gateway_webhook_inbox')->where('id', $id)->update(['status' => 'processed', 'processed_at' => $this->now()]);
        } catch (Throwable $e) {
            // The provider still gets "OK": the sweep asks it again every few minutes, so nothing is lost.
            report($e);
            $central->table('gateway_webhook_inbox')->where('id', $id)->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 200), 'processed_at' => $this->now()]);
        }

        return response('OK', 200);
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
