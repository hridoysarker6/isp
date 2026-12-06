<?php

declare(strict_types=1);

use App\Domain\Api\Http\CorrelationId;
use App\Domain\Api\ProblemRenderer;
use App\Domain\Auth\Http\EnsureDeviceBound;
use App\Domain\Auth\Http\EnsureSessionIsValid;
use App\Domain\Permissions\AccessDenied;
use App\Domain\Permissions\Outcome;
use App\Domain\Permissions\PermissionException;
use App\Domain\Platform\ImpersonationReadOnly;
use App\Domain\Saas\LimitReached;
use App\Domain\Saas\ReadOnlyMode;
use App\Domain\Tenancy\Http\IdentifyTenant;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            // Staff API: same tenant-by-host rule as the pages (docs/14 §১).
            Route::middleware(['web', 'tenant', 'readonly.guard', 'impersonation.guard'])->prefix('api/v1')->group(base_path('routes/api.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->alias(['session.valid' => EnsureSessionIsValid::class, 'device.bound' => EnsureDeviceBound::class]);
        $middleware->validateCsrfTokens(except: ['api/v1/sms-forward', 'hooks/*', 'pay/return/*']);
        // The tenant must be known before sign-in checks and before rate limits (both read tenant settings).
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: IdentifyTenant::class);
        $middleware->prepend(CorrelationId::class); // first thing on every request
        $middleware->web(append: [
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Anything that fails under /api/* is answered as RFC 7807 problem+json.
        $exceptions->render(function (Throwable $e, Request $request) {
            $problems = app(ProblemRenderer::class);

            return $problems->applies($request) ? $problems->render($e) : null;
        });
        // Pages: a permission denial is a 403, a missing recent password check asks for one,
        // and a broken business rule (last owner, rank) comes back to the form as an error message.
        $exceptions->render(function (AccessDenied $e, Request $request) {
            if ($e->decision->outcome === Outcome::NeedsStepUp && ! $request->expectsJson()) {
                return back()->withErrors(['step_up' => 'Please confirm your password to continue.']);
            }

            return response('Forbidden', 403);
        });
        $exceptions->render(function (PermissionException $e) {
            return back()->withErrors(['user' => $e->getMessage()]);
        });
        $exceptions->render(function (LimitReached $e) {
            return back()->withErrors(['user' => $e->getMessage()]);
        });
        $exceptions->render(function (ImpersonationReadOnly $e) {
            return back()->withErrors(['readonly' => $e->getMessage()]);
        });
        $exceptions->render(function (ReadOnlyMode $e) {
            return back()->withErrors(['readonly' => $e->getMessage()]);
        });
    })->create();
