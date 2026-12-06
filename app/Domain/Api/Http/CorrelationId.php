<?php

declare(strict_types=1);

namespace App\Domain\Api\Http;

use App\Domain\Events\CorrelationContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/** One id per request: taken from the caller when it looks sane, else made here; echoed back and put on every log line. */
final class CorrelationId
{
    public function __construct(private readonly CorrelationContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $given = (string) $request->header('X-Correlation-Id', '');
        if (preg_match('/^[A-Za-z0-9._-]{8,64}$/', $given) === 1) {
            $this->context->set($given);
        }
        Log::shareContext(['correlation_id' => $this->context->id()]);

        $response = $next($request);
        $response->headers->set('X-Correlation-Id', $this->context->id());

        return $response;
    }
}
