<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Permissions\PermissionException;
use App\Domain\Service\PayLinks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The public "pay your bill" page a limited customer opens from an SMS. Signed link, no login. */
class PayPageController extends Controller
{
    public function __construct(private readonly PayLinks $links) {}

    public function show(string $uuid): Response
    {
        try {
            $page = $this->links->page($uuid);
        } catch (PermissionException) {
            abort(404);
        }

        return Inertia::render('PayNow', ['pay' => $page]);
    }

    public function claim(Request $request, string $uuid): RedirectResponse
    {
        $d = $request->validate(['trx_id' => ['required', 'string', 'max:30'], 'method' => ['required', 'string', 'max:10']]);
        $this->links->claim($uuid, trim($d['trx_id']), $d['method']);

        return back()->with('status', 'Thank you. We will check it and switch your line on.');
    }
}
