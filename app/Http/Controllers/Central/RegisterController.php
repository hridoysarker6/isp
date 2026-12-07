<?php

declare(strict_types=1);

namespace App\Http\Controllers\Central;

use App\Domain\Tenancy\Applications\ApplicationService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/** The public sign-up for a new ISP (on the base domain, no login). */
class RegisterController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('register/Register', ['baseDomain' => (string) config('tenancy.base_domain')]);
    }

    /** Live check while the applicant types the subdomain. */
    public function slug(Request $request, ApplicationService $service): JsonResponse
    {
        $slug = mb_strtolower((string) $request->query('slug', ''));

        return response()->json(['problem' => $slug === '' ? null : $service->slugProblem($slug)]);
    }

    public function store(Request $request, ApplicationService $service): RedirectResponse
    {
        // A hidden field real people never fill: bots that do are told it worked and nothing happens.
        if ($request->filled('website')) {
            return redirect()->route('register.sent');
        }
        $data = $request->validate([
            'isp_name' => ['required', 'string', 'min:2', 'max:120'],
            'slug' => ['required', 'string', 'max:30'],
            'owner_name' => ['required', 'string', 'min:2', 'max:120'],
            'owner_phone' => ['required', 'string', 'regex:/^(\+?88)?01[3-9][0-9]{8}$/'],
            'owner_email' => ['required', 'email:rfc', 'max:190'],
            'password' => ['required', 'string', Password::defaults(), 'confirmed'],
        ]);

        try {
            $service->submit([
                'isp_name' => $data['isp_name'], 'slug' => mb_strtolower($data['slug']), 'owner_name' => $data['owner_name'],
                'owner_phone' => $data['owner_phone'], 'owner_email' => $data['owner_email'], 'password' => $data['password'],
            ], $request->ip());
        } catch (InvalidArgumentException $e) {
            $field = $e->getMessage() === 'email_in_use' ? 'owner_email' : 'slug';

            return back()->withErrors([$field => $e->getMessage()])->withInput($request->except('password', 'password_confirmation'));
        }

        return redirect()->route('register.sent');
    }

    public function sent(): Response
    {
        return Inertia::render('register/Notice', ['kind' => 'sent']);
    }

    public function verify(ApplicationService $service, string $token): Response
    {
        return Inertia::render('register/Notice', ['kind' => $service->verifyEmail($token) === null ? 'invalid' : 'verified']);
    }
}
