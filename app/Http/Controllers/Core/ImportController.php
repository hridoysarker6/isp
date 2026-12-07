<?php

declare(strict_types=1);

namespace App\Http\Controllers\Core;

use App\Domain\Core\Packages;
use App\Domain\Migration\ImportService;
use App\Domain\Migration\MigrationException;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ImportController extends Controller
{
    public function __construct(private readonly ImportService $imports, private readonly Packages $packages) {}

    public function index(Request $request): Response
    {
        return Inertia::render('admin/Imports', ['batches' => $this->imports->batches($this->actor($request))]);
    }

    /** A small example file, with the headings the importer understands, so a customer list can be prepared in the same shape. */
    public function sample(): StreamedResponse
    {
        $rows = [
            ['Customer ID', 'Name', 'Mobile', 'Alt phone', 'Address', 'Area', 'Username', 'Password', 'Package', 'Status', 'Join date', 'Due'],
            ['1001', 'Rahim Uddin', '01711000001', '01811000001', 'House 12, Road 3, Mirpur', 'Mirpur', 'rahim1001', 'Ab12cd34', 'Home 10 Mbps', 'Active', '2025-01-15', '0'],
            ['1002', 'Karim Hossain', '01911000002', '', 'Flat 4B, Uttara Sector 7', 'Uttara', 'karim1002', 'Xy98zw76', 'Home 20 Mbps', 'Active', '2025-03-02', '500'],
            ['1003', 'Salma Begum', '01611000003', '', 'Village Rampur, Savar', 'Savar', 'salma1003', 'Qw45er67', 'Home 10 Mbps', 'Inactive', '2024-11-20', '1200'],
        ];

        return response()->streamDownload(function () use ($rows): void {
            $writer = new Writer;
            $writer->openToFile('php://output');
            foreach ($rows as $r) {
                $writer->addRow(Row::fromValues($r));
            }
            $writer->close();
        }, 'customer-import-sample.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    public function upload(Request $request): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:20480']]);
        $file = $request->file('file');
        try {
            $id = $this->imports->upload($this->actor($request), (string) $file?->getRealPath(), (string) $file?->getClientOriginalName());
        } catch (MigrationException $e) {
            return back()->withErrors(['migration' => $e->getMessage()]);
        }

        return redirect()->route('admin.imports.show', ['batch' => $id]);
    }

    public function show(Request $request, int $batch): Response
    {
        $actor = $this->actor($request);

        return Inertia::render('admin/ImportShow', [
            'batch' => $this->imports->show($actor, $batch),
            'packages' => array_map(fn (array $p): array => ['id' => $p['id'], 'name' => $p['name'], 'code' => $p['code']], $this->packages->list($actor)),
        ]);
    }

    public function mapping(Request $request, int $batch): RedirectResponse
    {
        $d = $request->validate([
            'columns' => ['required', 'array'], 'columns.*' => ['nullable', 'string'],
            'package_map' => ['nullable', 'array'], 'package_map.*' => ['nullable', 'integer'],
            'status_map' => ['nullable', 'array'], 'status_map.*' => ['nullable', 'in:new,active,left,blocked'],
            'date_format' => ['required', 'in:dmy,mdy'],
        ]);

        return $this->guard(fn () => $this->imports->saveMapping(
            $this->actor($request), $batch, array_map(fn ($v): string => (string) $v, $d['columns']),
            array_map('intval', array_filter($d['package_map'] ?? [], fn ($v): bool => $v !== null && $v !== '')),
            array_filter($d['status_map'] ?? [], fn ($v): bool => $v !== null && $v !== ''), $d['date_format'],
        ));
    }

    public function check(Request $request, int $batch): RedirectResponse
    {
        return $this->guard(fn () => $this->imports->check($this->actor($request), $batch));
    }

    public function commit(Request $request, int $batch): RedirectResponse
    {
        return $this->guard(fn () => $this->imports->commit($this->actor($request), $batch, $request->boolean('allow_partial')));
    }

    public function undo(Request $request, int $batch): RedirectResponse
    {
        return $this->guard(fn () => $this->imports->undo($this->actor($request), $batch));
    }

    public function errors(Request $request, int $batch): StreamedResponse
    {
        $lines = $this->imports->errorRows($this->actor($request), $batch);

        return response()->streamDownload(function () use ($lines): void {
            $out = fopen('php://output', 'w') ?: throw new RuntimeException('No output stream.');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel opens Bangla text correctly
            foreach ($lines as $line) {
                fputcsv($out, $line);
            }
            fclose($out);
        }, "import-{$batch}-errors.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function guard(\Closure $do): RedirectResponse
    {
        try {
            $do();
        } catch (MigrationException $e) {
            return back()->withErrors(['migration' => $e->getMessage()]);
        }

        return back();
    }

    private function actor(Request $request): int
    {
        return (int) $request->user()?->getAuthIdentifier();
    }
}
