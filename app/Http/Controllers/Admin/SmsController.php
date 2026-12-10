<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Permissions\PermissionResolver;
use App\Domain\Sms\HttpSmsGateway;
use App\Domain\Sms\Messaging;
use App\Domain\Sms\SmsGatewayAccount;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class SmsController extends Controller
{
    use ResolvesActor;

    public function __construct(private readonly Messaging $sms, private readonly SmsGatewayAccount $gateway, private readonly PermissionResolver $permissions) {}

    public function index(Request $request): Response
    {
        return Inertia::render('admin/Sms', [
            'templates' => $this->sms->templates(),
            'messages' => $this->sms->recent($this->actor($request)),
            'credit' => $this->sms->balance(),
            'gateway' => $this->permissions->check($this->actor($request), 'sms.gateway.manage', null, null, true)->allowed()
                ? $this->gateway->view($this->actor($request)) : null,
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

    public function gateway(Request $request): RedirectResponse
    {
        /** @var array{url: string, method: string, format: string, number_format: string, params?: ?string, success_text?: ?string} $d */
        $d = $request->validate([
            'url' => ['required', 'url:http,https', 'max:300'],
            'method' => ['required', Rule::in(['get', 'post'])],
            'format' => ['required', Rule::in(['form', 'json'])],
            'number_format' => ['required', Rule::in(['international', 'local'])],
            'params' => ['nullable', 'string', 'max:2000'],
            'success_text' => ['nullable', 'string', 'max:100'],
        ]);
        $this->gateway->save($this->actor($request), $d);

        return back()->with('status', 'Saved. Send a test SMS to start using it.');
    }

    public function test(Request $request, HttpSmsGateway $sender): RedirectResponse
    {
        $d = $request->validate(['phone' => ['required', 'regex:/^(\+?88)?01[3-9]\d{8}$/']]);
        $r = $this->gateway->test($this->actor($request), (string) $d['phone'], $sender);

        return back()->with('status', $r['ok'] ? $r['message'] : null);
    }
}
