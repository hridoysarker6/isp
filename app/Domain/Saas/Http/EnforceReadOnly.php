<?php

declare(strict_types=1);

namespace App\Domain\Saas\Http;

use App\Domain\Saas\ReadOnlyMode;
use App\Domain\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** While the ISP is read-only, every write is refused except the always-open routes (login, money entry, reactivation). */
final class EnforceReadOnly
{
    public function __construct(private readonly TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->context->has() && $this->context->current()->status === 'readonly' && ! $request->isMethodSafe() && ! $this->allowed($request)) {
            throw new ReadOnlyMode;
        }

        return $next($request);
    }

    private function allowed(Request $request): bool
    {
        $name = (string) $request->route()?->getName();

        foreach ((array) config('saas.readonly_allowed_routes') as $pattern) {
            if ($name !== '' && fnmatch((string) $pattern, $name)) {
                return true;
            }
        }

        return false;
    }
}
