<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Billing\BillingViews;
use App\Domain\Service\Tickets;
use App\Http\Controllers\Concerns\RespondsWithContact;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class TicketController extends Controller
{
    use ResolvesActor;
    use RespondsWithContact;

    public function __construct(private readonly Tickets $tickets, private readonly BillingViews $views) {}

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);
        $status = (string) $request->query('status', 'open');
        $open = (int) $request->query('open', 0);
        $zone = (int) $request->query('zone', 0);
        $reason = (string) $request->query('reason', '');
        $dispatcher = $this->tickets->isDispatcher($actor);
        $detail = $open > 0 ? $this->tickets->show($actor, $open) : null;

        return Inertia::render('admin/Tickets', [
            'tickets' => $this->tickets->list($actor, $status, 100, $zone > 0 ? $zone : null, $reason !== '' ? $reason : null),
            'status' => $status,
            'zoneFilter' => $zone,
            'reasonFilter' => $reason,
            'detail' => $detail,
            'categories' => Tickets::CATEGORIES,
            'reasons' => $this->tickets->reasons(false),
            'zones' => DB::connection('tenant')->table('zones')->where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($z): array => (array) $z)->all(),
            'technicians' => $this->tickets->technicians($actor),
            'loadWarn' => Tickets::LOAD_WARN,
            'isDispatcher' => $dispatcher,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'customer_code' => ['required', 'string', 'max:30'], 'subject' => ['required', 'string', 'max:160'], 'body' => ['nullable', 'string', 'max:4000'],
            'category' => ['required', Rule::in(Tickets::CATEGORIES)], 'priority' => ['required', Rule::in(Tickets::PRIORITIES)], 'reason' => ['required', 'string', 'max:24'],
        ]);
        $found = $this->views->customerByCode($this->actor($request), $d['customer_code']);
        $id = $this->tickets->create($this->actor($request), $found['customer']['id'], $d['subject'], $d['body'] ?? null, $d['category'], $d['priority'], null, 'staff', $d['reason']);

        return redirect()->route('admin.tickets', ['open' => $id])->with('status', 'Ticket opened.');
    }

    /** With no user_id the ticket is taken by the person pressing the button. */
    public function assign(Request $request, int $ticket): RedirectResponse
    {
        $d = $request->validate(['user_id' => ['nullable', 'integer']]);
        $to = isset($d['user_id']) ? (int) $d['user_id'] : $this->actor($request);
        $this->tickets->assign($this->actor($request), $ticket, $to);

        return back()->with('status', 'Ticket assigned.');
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

    public function contact(Request $request, int $ticket): JsonResponse
    {
        return $this->contactJson(fn (): array => $this->tickets->contact($this->actor($request), $ticket));
    }

    public function zones(Request $request, int $user): RedirectResponse
    {
        $d = $request->validate(['zone_ids' => ['present', 'array'], 'zone_ids.*' => ['integer']]);
        $this->tickets->setTechnicianZones($this->actor($request), $user, array_values(array_map('intval', $d['zone_ids'])));

        return back()->with('status', 'Saved.');
    }

    public function reasonAdd(Request $request): RedirectResponse
    {
        $d = $request->validate(['name' => ['required', 'string', 'max:80']]);
        $this->tickets->addReason($this->actor($request), $d['name']);

        return back()->with('status', 'Saved.');
    }

    public function reasonToggle(Request $request, string $code): RedirectResponse
    {
        $this->tickets->toggleReason($this->actor($request), $code);

        return back()->with('status', 'Saved.');
    }
}
