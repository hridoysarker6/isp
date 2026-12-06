<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Http;

use App\Domain\Tenancy\Models\TenantDomain;
use App\Domain\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Tenant comes from the request host only; never from a header or query (docs/14 §1). */
final class IdentifyTenant
{
    public function __construct(private readonly TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $domain = TenantDomain::query()
            ->with('tenant')
            ->where('domain', strtolower($request->getHost()))
            ->first();

        $tenant = $domain?->tenant;
        abort_if($tenant === null || $tenant->isTerminated(), 404);
        abort_if($tenant->status === 'suspended', 403, 'Account suspended.');

        /** @var Response */
        return $this->context->run($tenant->toCurrent(), fn () => $next($request));
    }
}
