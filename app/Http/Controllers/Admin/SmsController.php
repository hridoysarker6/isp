<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Sms\Messaging;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SmsController extends Controller
{
    use ResolvesActor;

    public function __construct(private readonly Messaging $sms) {}

    public function index(Request $request): Response
    {
        return Inertia::render('admin/Sms', [
            'templates' => $this->sms->templates(),
            'messages' => $this->sms->recent($this->actor($request)),
            'credit' => $this->sms->balance(),
        ]);
    }

    public function template(Request $request, string $code): RedirectResponse
    {
        $d = $request->validate(['body' => ['required', 'string', 'min:5', 'max:500']]);
        $this->sms->saveTemplate($this->actor($request), $code, $d['body']);

        return back()->with('status', 'Template saved.');
    }

    public function topUp(Request $request): RedirectResponse
    {
        $d = $request->validate(['segments' => ['required', 'integer', 'min:1', 'max:1000000']]);
        $this->sms->topUp($this->actor($request), (int) $d['segments']);

        return back()->with('status', 'SMS credit added.');
    }
}
