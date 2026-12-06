<?php

declare(strict_types=1);

namespace App\Http\Controllers\Central;

use App\Domain\Platform\PlatformUser;
use App\Domain\Tenancy\Applications\ApplicationService;
use App\Domain\Tenancy\Applications\TenantApplication;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/** Our staff reviewing ISP sign-ups. Approving is what creates the ISP. */
class ApplicationController extends Controller
{
    public function index(Request $request): Response
    {
        $this->allow($request, 'tenants.view');

        return Inertia::render('central/Applications', [
            'applications' => TenantApplication::query()->orderByRaw("FIELD(status, 'pending_review', 'approved', 'failed', 'pending_email', 'active', 'rejected')")->orderByDesc('id')->limit(200)
                ->get(['id', 'isp_name', 'slug', 'owner_name', 'owner_email', 'status', 'created_at'])->all(),
            'baseDomain' => (string) config('tenancy.base_domain'),
        ]);
    }

    public function show(Request $request, ApplicationService $service, int $application): Response
    {
        $this->allow($request, 'tenants.view');
        $app = TenantApplication::query()->findOrFail($application);

        return Inertia::render('central/ApplicationShow', [
            'application' => $app->only(['id', 'isp_name', 'slug', 'owner_name', 'owner_phone', 'owner_email', 'status', 'reject_reason', 'tenant_id', 'ip', 'created_at', 'email_verified_at', 'reviewed_at']),
            'progress' => $service->progress($app),
            'baseDomain' => (string) config('tenancy.base_domain'),
            'can' => ['manage' => $request->user('platform')?->can('tenants.manage') ?? false],
        ]);
    }

    public function approve(Request $request, ApplicationService $service, int $application): RedirectResponse
    {
        $this->allow($request, 'tenants.manage');

        return $this->act(fn () => $service->approve(TenantApplication::query()->findOrFail($application), $this->actorId($request), $request->ip()), $application);
    }

    public function reject(Request $request, ApplicationService $service, int $application): RedirectResponse
    {
        $this->allow($request, 'tenants.manage');
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);

        return $this->act(fn () => $service->reject(TenantApplication::query()->findOrFail($application), $this->actorId($request), $data['reason'], $request->ip()), $application);
    }

    public function retry(Request $request, ApplicationService $service, int $application): RedirectResponse
    {
        $this->allow($request, 'tenants.manage');

        return $this->act(fn () => $service->retry(TenantApplication::query()->findOrFail($application), $this->actorId($request), $request->ip()), $application);
    }

    private function act(callable $do, int $application): RedirectResponse
    {
        try {
            $do();
        } catch (InvalidArgumentException $e) {
            return redirect("/applications/{$application}")->withErrors(['action' => $e->getMessage()]);
        }

        return redirect("/applications/{$application}");
    }

    private function actorId(Request $request): int
    {
        $u = $request->user('platform');
        assert($u instanceof PlatformUser);

        return (int) $u->getAuthIdentifier();
    }

    private function allow(Request $request, string $permission): void
    {
        abort_unless($request->user('platform')?->can($permission) === true, 403);
    }
}
