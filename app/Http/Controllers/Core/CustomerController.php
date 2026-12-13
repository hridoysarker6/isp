<?php

declare(strict_types=1);

namespace App\Http\Controllers\Core;

use App\Domain\Core\CustomerExtras;
use App\Domain\Core\Customers;
use App\Domain\Core\OrgStructure;
use App\Domain\Core\Packages;
use App\Domain\Payments\MoneyAccounts;
use App\Domain\Payments\TellerSessions;
use App\Domain\Permissions\AccessDenied;
use App\Domain\Permissions\PermissionResolver;
use App\Domain\Service\Tickets;
use App\Http\Controllers\Concerns\RespondsWithContact;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class CustomerController extends Controller
{
    use RespondsWithContact;

    public function __construct(
        private readonly Customers $customers,
        private readonly OrgStructure $org,
        private readonly Packages $packages,
        private readonly CustomerExtras $extras,
    ) {}

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);
        $can = fn (string $p): bool => app(PermissionResolver::class)->check($actor, $p, readOnly: true)->allowed();
        $result = $this->customers->search(
            $actor,
            $request->string('q')->toString() ?: null,
            $request->string('status')->toString() ?: null,
            25,
            $request->integer('after') ?: null,
            $request->integer('zone') ?: null,
            $request->integer('package') ?: null,
            $request->string('card')->toString() ?: null,
        );

        return Inertia::render('customers/Index', [
            'customers' => $result['data'],
            'next' => $result['next_cursor'],
            'filters' => ['q' => $request->string('q')->toString(), 'status' => $request->string('status')->toString(), 'zone' => $request->integer('zone'), 'package' => $request->integer('package'), 'card' => $request->string('card')->toString()],
            'summary' => $this->customers->summary($actor),
            'tree' => $this->org->tree($actor),
            'packages' => collect($this->packages->list($actor))->where('is_active', true)->values()->all(),
            // what the row actions need; each part only for someone who may use it (the server checks again on submit)
            'accounts' => $can('payments.receive.cash') || $can('payments.receive.digital_manual') ? app(MoneyAccounts::class)->list() : [],
            // cash at the counter needs the person's own open counter session
            'tellerOpen' => $can('payments.receive.cash') && app(TellerSessions::class)->openFor($actor) !== null,
            'ticket' => $can('tickets.create') ? ['categories' => Tickets::CATEGORIES, 'priorities' => Tickets::PRIORITIES, 'reasons' => app(Tickets::class)->reasons()] : null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'string', 'max:20'],
            'phone_alt' => ['nullable', 'string', 'max:20'],
            'address' => ['nullable', 'string', 'max:255'],
            'area' => ['nullable', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:190'],
            'customer_type' => ['nullable', Rule::in(['individual', 'corporate'])],
            'branch_id' => ['nullable', 'integer'],
            'zone_id' => ['nullable', 'integer'],
            'pop_id' => ['nullable', 'integer'],
            'package_id' => ['nullable', 'integer'],
            'pppoe_username' => ['nullable', 'string', 'max:60', 'regex:/^[A-Za-z0-9._@-]+$/'],
            'pppoe_password' => ['nullable', 'string', 'max:60'],
        ]);
        $actor = $this->actor($request);
        $made = $this->customers->create($actor, $data);
        if (! empty($data['package_id'])) {
            $this->customers->addConnection($actor, $made['id'], (int) $data['package_id'], $data['pppoe_username'] ?? null, $data['pppoe_password'] ?? null, $data['pop_id'] ?? null);
        }

        return redirect()->route('customers.show', ['customer' => $made['id']]);
    }

    public function show(Request $request, int $customer): Response
    {
        $actor = $this->actor($request);
        $data = $this->customers->show($actor, $customer);
        $data['payment_numbers'] = $this->extras->paymentNumbers($actor, $customer);
        try {
            $data['documents'] = $this->extras->documents($actor, $customer);
        } catch (AccessDenied) {
            $data['documents'] = null; // this user may not see KYC files
        }

        return Inertia::render('customers/Show', ['customer' => $data]);
    }

    public function contact(Request $request, int $customer): JsonResponse
    {
        return $this->contactJson(fn (): array => $this->customers->contactLinks($this->actor($request), $customer));
    }

    public function status(Request $request, int $customer): RedirectResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(Customers::STATUSES)], 'reason' => ['nullable', 'string', 'max:255']]);
        $this->customers->setStatus($this->actor($request), $customer, $data['status'], $data['reason'] ?? null);

        return back();
    }

    private function actor(Request $request): int
    {
        return (int) $request->user()?->getAuthIdentifier();
    }
}
