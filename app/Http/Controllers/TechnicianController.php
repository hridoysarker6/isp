<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Service\Tickets;
use App\Http\Controllers\Concerns\RespondsWithContact;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The technician's phone page: only the tickets assigned to them (Tickets enforces that), start, note, close. */
class TechnicianController extends Controller
{
    use RespondsWithContact;

    public function __construct(private readonly Tickets $tickets) {}

    public function index(Request $request): Response
    {
        $me = (int) $request->user()?->getAuthIdentifier();
        $open = (int) $request->query('open', 0);

        return Inertia::render('technician/Home', [
            'tickets' => $this->tickets->list($me, 'open'),
            'detail' => $open > 0 ? $this->tickets->show($me, $open) : null,
            'doneToday' => collect($this->tickets->technicians($me))->firstWhere('id', $me)['done_today'] ?? 0,
        ]);
    }

    public function start(Request $request, int $ticket): RedirectResponse
    {
        $this->tickets->start((int) $request->user()?->getAuthIdentifier(), $ticket);

        return back()->with('status', 'Started.');
    }

    public function comment(Request $request, int $ticket): RedirectResponse
    {
        $d = $request->validate(['body' => ['required', 'string', 'max:4000']]);
        $this->tickets->comment((int) $request->user()?->getAuthIdentifier(), $ticket, $d['body']);

        return back();
    }

    public function contact(Request $request, int $ticket): JsonResponse
    {
        return $this->contactJson(fn (): array => $this->tickets->contact((int) $request->user()?->getAuthIdentifier(), $ticket));
    }

    public function close(Request $request, int $ticket): RedirectResponse
    {
        $this->tickets->close((int) $request->user()?->getAuthIdentifier(), $ticket);

        return redirect()->route('technician.home')->with('status', 'Ticket closed.');
    }
}
