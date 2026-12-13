<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\PermissionException;
use App\Domain\Reports\Analytics;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AnalyticsController extends Controller
{
    public function __construct(
        private readonly Analytics $analytics,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
    ) {}

    public function index(Request $request): Response
    {
        $actor = (int) $request->user()?->getAuthIdentifier();
        $modules = $this->analytics->modules($actor);
        abort_if($modules === [], 403);
        [$module, $from, $to, $zone] = $this->filters($request, $modules[0]);

        $report = $error = null;
        try {
            $report = $this->analytics->report($actor, $module, $from, $to, $zone);
        } catch (PermissionException $e) {
            $error = $e->getMessage();
        }

        return Inertia::render('admin/Analytics', [
            'modules' => $modules,
            'filters' => ['module' => $module, 'from' => $from, 'to' => $to, 'zone' => $zone],
            'zones' => DB::connection('tenant')->table('zones')->orderBy('name')->get(['id', 'name']),
            'report' => $report,
            'error' => $error,
        ]);
    }

    /** The table of a report as a file. */
    public function csv(Request $request): StreamedResponse
    {
        $actor = (int) $request->user()?->getAuthIdentifier();
        [$module, $from, $to, $zone] = $this->filters($request, 'customers');
        try {
            $table = $this->analytics->report($actor, $module, $from, $to, $zone)['table'];
        } catch (PermissionException $e) {
            abort(422, $e->getMessage());
        }
        $this->audit->record($actor, 'report.exported', 'allowed', 'report', null, meta: ['module' => $module, 'from' => $from, 'to' => $to, 'rows' => count($table['rows'])]);

        return response()->streamDownload(function () use ($table): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF"); // so Excel reads Bangla names correctly
            fputcsv($out, array_column($table['columns'], 'label'), escape: '');
            foreach ($table['rows'] as $row) {
                $cells = [];
                foreach ($row as $i => $cell) {
                    $cells[] = $this->cell($cell, $table['columns'][$i]['kind']);
                }
                fputcsv($out, $cells, escape: '');
            }
            fclose($out);
        }, "{$module}-{$from}-to-{$to}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function cell(int|string $value, string $kind): string
    {
        if ($kind === 'money') {
            $minor = (int) $value;

            return ($minor < 0 ? '-' : '').intdiv(abs($minor), 100).'.'.str_pad((string) (abs($minor) % 100), 2, '0', STR_PAD_LEFT);
        }
        $text = (string) $value;

        // a name that starts like a formula must not run when the file is opened in a spreadsheet
        return is_string($value) && preg_match('/^[=+\-@\t\r]/', $text) === 1 ? "'".$text : $text;
    }

    /** @return array{0: string, 1: string, 2: string, 3: int|null} */
    private function filters(Request $request, string $default): array
    {
        $today = CarbonImmutable::instance($this->clock->now())->setTimezone('Asia/Dhaka');
        $text = fn (string $key, string $fallback): string => is_string($v = $request->query($key)) && $v !== '' ? $v : $fallback;
        $zone = (int) $text('zone', '0');

        return [
            $text('module', $default),
            $text('from', $today->startOfMonth()->subMonths(5)->toDateString()),
            $text('to', $today->toDateString()),
            $zone > 0 ? $zone : null,
        ];
    }
}
