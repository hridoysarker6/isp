<?php

declare(strict_types=1);

namespace App\Http\Controllers\Central;

use App\Domain\Platform\PlatformAudit;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** What every ISP has paid us, newest first, with a numbered receipt for each payment. */
class PaymentController extends Controller
{
    private const METHODS = ['cash', 'bank', 'bkash', 'nagad', 'other'];

    public function index(Request $request): Response
    {
        $this->allow($request);
        [$f, $q] = $this->filtered($request);
        $rows = (clone $q)->orderByDesc('saas_payments.id')->limit(300)->get($this->columns())->map(fn (stdClass $r): array => $this->row($r))->all();

        return Inertia::render('central/Payments', [
            'filters' => $f, 'rows' => array_values($rows),
            'totals' => ['count' => (clone $q)->count(), 'amount_minor' => (int) (clone $q)->sum('saas_payments.amount_minor')],
            'tenants' => DB::connection('central')->table('tenants')->orderBy('name')->get(['id', 'name'])->all(),
            'methods' => self::METHODS,
        ]);
    }

    public function csv(Request $request, PlatformAudit $audit): StreamedResponse
    {
        $this->allow($request);
        [$f, $q] = $this->filtered($request);
        $rows = $q->orderBy('saas_payments.id')->limit(5000)->get($this->columns());
        $audit->record((int) $request->user('platform')?->getAuthIdentifier(), 'saas.payments_exported', 'allowed', $f['tenant'] > 0 ? $f['tenant'] : null, ['rows' => $rows->count()], $request->ip());
        // text starting with = + - @ would run as a formula in Excel
        $safe = fn (?string $v): string => $v !== null && preg_match('/^[=+\-@]/', $v) === 1 ? "'".$v : (string) $v;

        return response()->streamDownload(function () use ($rows, $safe): void {
            $out = fopen('php://output', 'w') ?: throw new RuntimeException('No output stream.');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['receipt', 'recorded_at_utc', 'isp', 'plan', 'amount', 'method', 'reference', 'period_start', 'period_end', 'recorded_by', 'note']);
            foreach ($rows as $r) {
                fputcsv($out, [$this->number((int) $r->id), $r->created_at, $safe($r->tenant), $safe($r->plan), (int) $r->amount_minor / 100, $r->method, $safe($r->reference), $r->period_start, $r->period_end, $safe($r->who), $safe($r->note)]);
            }
            fclose($out);
        }, 'isp-payments.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function receipt(Request $request, int $payment): Response
    {
        $this->allow($request);
        $r = DB::connection('central')->table('saas_payments')->join('tenants', 'tenants.id', '=', 'saas_payments.tenant_id')->leftJoin('saas_plans', 'saas_plans.id', '=', 'saas_payments.plan_id')
            ->leftJoin('platform_users', 'platform_users.id', '=', 'saas_payments.recorded_by')->where('saas_payments.id', $payment)->first($this->columns());
        abort_if($r === null, 404);

        return Inertia::render('central/PaymentReceipt', ['payment' => $this->row($r), 'issuer' => (string) config('app.name')]);
    }

    /** @return array{0: array{tenant: int, from: string, to: string, method: string}, 1: Builder} */
    private function filtered(Request $request): array
    {
        $tenant = (int) $request->query('tenant', 0);
        $method = (string) $request->query('method', '');
        $from = $this->day((string) $request->query('from', ''));
        $to = $this->day((string) $request->query('to', ''));
        $q = DB::connection('central')->table('saas_payments')->join('tenants', 'tenants.id', '=', 'saas_payments.tenant_id')->leftJoin('saas_plans', 'saas_plans.id', '=', 'saas_payments.plan_id')
            ->leftJoin('platform_users', 'platform_users.id', '=', 'saas_payments.recorded_by');
        if ($tenant > 0) {
            $q->where('saas_payments.tenant_id', $tenant);
        }
        if (in_array($method, self::METHODS, true)) {
            $q->where('saas_payments.method', $method);
        }
        if ($from !== '') {
            $q->where('saas_payments.created_at', '>=', $from.' 00:00:00');
        }
        if ($to !== '') {
            $q->where('saas_payments.created_at', '<=', $to.' 23:59:59');
        }

        return [['tenant' => $tenant, 'from' => $from, 'to' => $to, 'method' => in_array($method, self::METHODS, true) ? $method : ''], $q];
    }

    private function day(string $v): string
    {
        try {
            $d = $v === '' ? null : CarbonImmutable::createFromFormat('!Y-m-d', $v);
        } catch (InvalidFormatException) {
            $d = null;
        }

        return $d !== null && $d->format('Y-m-d') === $v ? $v : '';
    }

    /** @return list<string> */
    private function columns(): array
    {
        return ['saas_payments.id', 'saas_payments.tenant_id', 'tenants.name as tenant', 'saas_plans.name as plan', 'saas_payments.amount_minor', 'saas_payments.method', 'saas_payments.reference',
            'saas_payments.period_start', 'saas_payments.period_end', 'saas_payments.note', 'saas_payments.created_at', 'platform_users.name as who'];
    }

    /** @return array<string, mixed> */
    private function row(stdClass $r): array
    {
        return ['id' => (int) $r->id, 'number' => $this->number((int) $r->id), 'tenant_id' => (int) $r->tenant_id, 'tenant' => (string) $r->tenant, 'plan' => $r->plan, 'amount_minor' => (int) $r->amount_minor,
            'method' => (string) $r->method, 'reference' => $r->reference, 'period_start' => (string) $r->period_start, 'period_end' => (string) $r->period_end, 'note' => $r->note,
            'created_at' => (string) $r->created_at, 'who' => $r->who];
    }

    private function number(int $id): string
    {
        return 'SP-'.str_pad((string) $id, 6, '0', STR_PAD_LEFT);
    }

    private function allow(Request $request): void
    {
        abort_unless($request->user('platform')?->can('tenants.view') === true, 403);
    }
}
