<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Billing\BusinessClock;
use App\Domain\Migration\FinancialCutover;
use App\Domain\Migration\MigrationException;
use App\Domain\Migration\MigrationParity;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CutoverController extends Controller
{
    use ResolvesActor;

    public function __construct(private readonly MigrationParity $parity, private readonly FinancialCutover $cutover, private readonly BusinessClock $clock) {}

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);
        $list = (string) $request->query('list', '');

        return Inertia::render('admin/Cutover', [
            'report' => $this->parity->report($actor),
            'readiness' => $this->cutover->readiness($actor),
            'list' => $list === '' ? null : ['kind' => $list, 'rows' => $this->parity->rows($actor, $list)],
            'today' => $this->clock->today()->toDateString(),
        ]);
    }

    public function csv(Request $request, string $kind): StreamedResponse
    {
        $rows = $this->parity->rows($this->actor($request), $kind, 100000);

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w') ?: throw new RuntimeException('No output stream.');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['code', 'name', 'phone', 'package', 'package_price', 'legacy_balance']);
            foreach ($rows as $r) {
                // a name starting with = + - @ would run as a formula in Excel
                $name = preg_match('/^[=+\-@]/', (string) $r['name']) === 1 ? "'".$r['name'] : $r['name'];
                fputcsv($out, [$r['code'], $name, $r['phone'], $r['package'], $r['price_minor'] / 100, $r['balance_minor'] / 100]);
            }
            fclose($out);
        }, "cutover-{$kind}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function execute(Request $request): RedirectResponse
    {
        $d = $request->validate(['cutoff_date' => ['required', 'date_format:Y-m-d'], 'due_in_days' => ['required', 'integer', 'min:0', 'max:60'], 'confirm_customers' => ['required', 'integer', 'min:0']]);

        return $this->guard(fn () => $this->cutover->execute($this->actor($request), $d['cutoff_date'], (int) $d['due_in_days'], (int) $d['confirm_customers']), 'The system is live. Opening balances are in the ledger.');
    }

    public function rollback(Request $request): RedirectResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        return $this->guard(fn () => $this->cutover->rollback($this->actor($request), $d['reason']), 'The cut-over was undone. The system is back in shadow mode.');
    }

    private function guard(\Closure $do, string $ok): RedirectResponse
    {
        try {
            $do();
        } catch (MigrationException $e) {
            return back()->withErrors(['migration' => $e->getMessage()]);
        }

        return back()->with('status', $ok);
    }
}
