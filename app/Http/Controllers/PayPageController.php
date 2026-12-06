<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Payments\Gateways\GatewayCatalog;
use App\Domain\Payments\Gateways\PaymentIntents;
use App\Domain\Permissions\PermissionException;
use App\Domain\Service\PayLinks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/** The public "pay your bill" page a limited customer opens from an SMS. Signed link, no login. */
class PayPageController extends Controller
{
    public function __construct(private readonly PayLinks $links, private readonly PaymentIntents $intents) {}

    public function show(string $uuid): Response
    {
        try {
            $page = $this->links->page($uuid);
        } catch (PermissionException) {
            abort(404);
        }

        $online = array_map(fn (string $p): array => ['provider' => $p, 'label' => GatewayCatalog::providers()[$p]['label']], $this->intents->available());

        return Inertia::render('PayNow', ['pay' => $page + ['online' => $online, 'online_url' => URL::signedRoute('pay.online', ['uuid' => $uuid])]]);
    }

    public function claim(Request $request, string $uuid): RedirectResponse
    {
        $d = $request->validate(['trx_id' => ['required', 'string', 'max:30'], 'method' => ['required', 'string', 'max:10']]);
        $this->links->claim($uuid, trim($d['trx_id']), $d['method']);

        return back()->with('status', 'Thank you. We will check it and switch your line on.');
    }

    /** "Pay online": the amount is worked out here, never taken from the page. */
    public function online(Request $request, string $uuid): SymfonyResponse
    {
        $d = $request->validate(['provider' => ['required', 'string', 'max:20']]);

        return Inertia::location($this->intents->start($uuid, $d['provider'], $request->getScheme()));
    }

    /** Where the provider sends the customer back. What the URL says is only a hint: we ask the provider. */
    public function return(Request $request, string $intent): RedirectResponse
    {
        try {
            $r = $this->intents->process($intent, array_map('strval', $request->only(['paymentID', 'status', 'val_id'])));
        } catch (PermissionException) {
            abort(404);
        }
        abort_if($r['connection_uuid'] === null, 404);
        $say = match ($r['status']) {
            'succeeded' => 'Payment received. Thank you. Your line switches on within a minute or two.',
            'test_succeeded' => 'The test payment worked. Nothing was recorded as money received.',
            'failed', 'expired' => 'The payment was not completed. Nothing was taken, or it will be returned by the provider.',
            default => 'We are checking your payment. This can take a few minutes.',
        };

        return redirect($this->links->url($r['connection_uuid']))->with('status', $say);
    }
}
