<?php

declare(strict_types=1);

namespace App\Http\Controllers\Core;

use App\Domain\Core\CustomerExtras;
use App\Domain\Core\DataExport;
use App\Domain\Service\ServiceViews;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CustomerExtrasController extends Controller
{
    public function __construct(private readonly CustomerExtras $extras, private readonly DataExport $export, private readonly ServiceViews $service) {}

    public function tags(Request $request, int $customer): RedirectResponse
    {
        $d = $request->validate(['tags' => ['present', 'array', 'max:20'], 'tags.*' => ['string', 'max:30']]);
        $this->extras->setTags($this->actor($request), $customer, $d['tags']);

        return back();
    }

    public function addPaymentNumber(Request $request, int $customer): RedirectResponse
    {
        $d = $request->validate(['method' => ['required', Rule::in(CustomerExtras::METHODS)], 'number' => ['required', 'string', 'max:40'], 'label' => ['nullable', 'string', 'max:60']]);
        $this->extras->addPaymentNumber($this->actor($request), $customer, $d['method'], $d['number'], $d['label'] ?? null);

        return back();
    }

    public function removePaymentNumber(Request $request, int $customer, int $number): RedirectResponse
    {
        $this->extras->removePaymentNumber($this->actor($request), $customer, $number);

        return back();
    }

    public function upload(Request $request, int $customer): RedirectResponse
    {
        $d = $request->validate(['kind' => ['required', Rule::in(CustomerExtras::KINDS)], 'file' => ['required', 'file', 'max:5120']]);
        $this->extras->uploadDocument($this->actor($request), $customer, $d['kind'], $request->file('file') ?? throw new RuntimeException('No file.'));

        return back();
    }

    public function approve(Request $request, int $customer, int $document): RedirectResponse
    {
        $this->extras->approveDocument($this->actor($request), $customer, $document);

        return back();
    }

    public function document(Request $request, int $customer, int $document): BinaryFileResponse
    {
        $f = $this->extras->openDocument($this->actor($request), $customer, $document);

        return response()->file($f['path'], ['Content-Type' => $f['mime'], 'Content-Disposition' => 'inline; filename="'.rawurlencode($f['name']).'"', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function connection(Request $request, int $customer, int $connection): Response
    {
        return Inertia::render('customers/Connection', [
            'connection' => $this->extras->connection($this->actor($request), $customer, $connection),
            'service' => $this->service->connection($this->actor($request), $customer, $connection),
        ]);
    }

    public function connectionStatus(Request $request, int $customer, int $connection): RedirectResponse
    {
        $d = $request->validate(['status' => ['required', Rule::in(['active', 'paused', 'terminated'])]]);
        $this->extras->setConnectionStatus($this->actor($request), $customer, $connection, $d['status']);

        return back();
    }

    public function export(Request $request): StreamedResponse
    {
        $lines = $this->export->customers($this->actor($request));

        return response()->streamDownload(function () use ($lines): void {
            $out = fopen('php://output', 'w') ?: throw new RuntimeException('No output stream.');
            fwrite($out, "\xEF\xBB\xBF");
            foreach ($lines as $line) {
                fputcsv($out, $line);
            }
            fclose($out);
        }, 'customers-'.date('Ymd').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function actor(Request $request): int
    {
        return (int) $request->user()?->getAuthIdentifier();
    }
}
