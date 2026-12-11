<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Approvals\ApprovalDesk;
use App\Domain\Billing\BusinessClock;
use App\Domain\Billing\Discounts;
use App\Domain\Permissions\PermissionException;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class DiscountController extends Controller
{
    use ResolvesActor;

    public function __construct(private readonly Discounts $discounts, private readonly ApprovalDesk $desk, private readonly BusinessClock $clock) {}

    public function index(Request $request): Response
    {
        return Inertia::render('admin/Discounts', ['discounts' => $this->discounts->list($this->actor($request)), 'today' => $this->clock->today()->toDateString()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'customer_code' => ['required', 'string', 'max:40'], 'type' => ['required', 'in:fixed,percent'], 'amount' => ['required', 'numeric', 'min:0.01', 'max:1000000'],
            'valid_from' => ['required', 'date_format:Y-m-d'], 'valid_to' => ['nullable', 'date_format:Y-m-d'], 'reason' => ['required', 'string', 'max:255'], 'connection_id' => ['nullable', 'integer'],
        ]);
        $customer = DB::connection('tenant')->table('customers')->where('code', trim($d['customer_code']))->value('id');
        if ($customer === null) {
            throw new PermissionException('No customer has this code.');
        }
        // percent is typed as 10 or 10.5 and kept in basis points; a fixed amount is typed in taka and kept in poisha
        $value = (int) round(((float) $d['amount']) * 100);
        $sent = $this->desk->discount($this->actor($request), (int) $customer, $d['type'], $value, $d['valid_from'], $d['valid_to'] ?? null, $d['reason'], isset($d['connection_id']) ? (int) $d['connection_id'] : null);

        return back()->with('status', $sent ? 'This is more than your limit, so it was sent for approval.' : 'The discount is given.');
    }

    public function stop(Request $request, int $discount): RedirectResponse
    {
        $this->discounts->stop($this->actor($request), $discount);

        return back()->with('status', 'The discount is stopped.');
    }
}
