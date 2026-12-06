<?php

declare(strict_types=1);

namespace App\Domain\Saas\Http;

use App\Domain\Saas\FeatureFlags;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Route middleware `feature:sms`: a module the plan does not include answers 404, as if it did not exist. */
final class RequireFeature
{
    public function __construct(private readonly FeatureFlags $flags) {}

    public function handle(Request $request, Closure $next, string $feature): Response
    {
        abort_unless($this->flags->enabled($feature), 404);

        return $next($request);
    }
}
