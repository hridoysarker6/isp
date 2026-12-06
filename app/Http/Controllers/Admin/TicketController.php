<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Billing\BillingViews;
use App\Domain\Service\Tickets;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class TicketController extends Controller
{
    use ResolvesActor;

    public function __construct(private readonly Tickets $tickets, private readonly BillingViews $views) {}

    public function index(Request $request): Response
    {
        $status = (string) $request->query('status', 'open');
        $open = (int) $request->query('open', 0);

        return Inertia::render('admin/Tickets', [
            'tickets' => $this->tickets->list($this->actor($request), $status),
            'status' => $status,
            'detail' => $open > 0 ? $this->tickets->show($this->actor($request), $open) : null,
            'categories' => Tickets::CATEGORIES,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'customer_code' => ['required', 'string', 'max:30'], 'subject' => ['required', 'string', 'max:160'], 'body' => ['nullable', 'string', 'max:4000'],
            'category' => ['required', Rule::in(Tickets::CATEGORIES)], 'priority' => ['required', Rule::in(Tickets::PRIORITIES)],
        ]);
        $found = $this->views->customerByCode($this->actor($request), $d['customer_code']);
        $id = $this->tickets->create($this->actor($request), $found['customer']['id'], $d['subject'], $d['body'] ?? null, $d['category'], $d['priority']);

        return redirect()->route('admin.tickets', ['open' => $id])->with('status', 'Ticket opened.');
    }

    public function assign(Request $request, int $ticket): RedirectResponse
    {
        $this->tickets->assign($this->actor($request), $ticket, $this->actor($request)); // "take it"

        return back()->with('status', 'Ticket assigned to you.');
    }

    public function comment(Request $request, int $ticket): RedirectResponse
    {
        $d = $request->validate(['body' => ['required', 'string', 'max:4000']]);
        $this->tickets->comment($this->actor($request), $ticket, $d['body']);

        return back();
    }

    public function close(Request $request, int $ticket): RedirectResponse
    {
        $this->tickets->close($this->actor($request), $ticket);

        return back()->with('status', 'Ticket closed.');
    }
}
