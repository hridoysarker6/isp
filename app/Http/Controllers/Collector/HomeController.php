<?php

declare(strict_types=1);

namespace App\Http\Controllers\Collector;

use App\Domain\Billing\Taka;
use App\Domain\Collector\CollectorApp;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use stdClass;

/** The collector's phone screen. Who the collector is comes from the signed-in login, never from the URL or the form. */
class HomeController extends Controller
{
    public function __construct(private readonly CollectorApp $app) {}

    public function index(Request $request): Response
    {
        return Inertia::render('collector/Home', $this->app->home($this->member($request)));
    }

    public function receive(Request $request): RedirectResponse
    {
        $d = $request->validate(['customer_id' => ['required', 'integer'], 'amount_taka' => ['required', 'string', 'max:20'], 'client_uuid' => ['required', 'uuid']]);
        $r = $this->app->receive($this->member($request), (int) $d['customer_id'], Taka::toMinor($d['amount_taka']), $d['client_uuid']);

        return back()->with('status', __('Received. Receipt :no', ['no' => $r['receipt_no']]));
    }

    public function sync(Request $request): JsonResponse
    {
        $d = $request->validate(['batch_uuid' => ['required', 'uuid'], 'items' => ['required', 'array', 'max:200'], 'items.*.client_uuid' => ['required', 'uuid'],
            'items.*.customer_id' => ['required', 'integer'], 'items.*.amount_taka' => ['required', 'string', 'max:20'], 'items.*.received_at' => ['required', 'date']]);
        $items = array_map(fn (array $i): array => ['client_uuid' => (string) $i['client_uuid'], 'customer_id' => (int) $i['customer_id'], 'amount_taka' => (string) $i['amount_taka'],
            'received_at' => CarbonImmutable::parse((string) $i['received_at'])->toIso8601String()], array_values($d['items']));

        return response()->json(['results' => $this->app->sync($this->member($request), $d['batch_uuid'], $items)]);
    }

    public function settle(Request $request): RedirectResponse
    {
        $d = $request->validate(['counted_taka' => ['required', 'string', 'max:20'], 'note' => ['nullable', 'string', 'max:255']]);
        $this->app->submitSettlement($this->member($request), $d['counted_taka'], $d['note'] ?? null);

        return back()->with('status', 'Handed over. The ISP will confirm it.');
    }

    private function member(Request $request): stdClass
    {
        return $this->app->membership((int) $request->user()?->getAuthIdentifier()) ?? abort(403);
    }
}
