<?php

declare(strict_types=1);

namespace App\Domain\Api;

use App\Domain\Events\CorrelationContext;
use App\Domain\Permissions\AccessDenied;
use App\Domain\Permissions\Outcome;
use App\Domain\Permissions\PermissionException;
use App\Domain\Platform\ImpersonationReadOnly;
use App\Domain\Saas\LimitReached;
use App\Domain\Saas\ReadOnlyMode;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** Turns any failure on /api/* into application/problem+json with a correlation id. */
final class ProblemRenderer
{
    public const TYPE_BASE = 'https://docs.isp.test/errors/';

    public function __construct(private readonly CorrelationContext $correlation) {}

    public function applies(Request $request): bool
    {
        return $request->is('api/*');
    }

    public function render(Throwable $e): JsonResponse
    {
        [$status, $code, $title, $detail, $errors] = match (true) {
            $e instanceof ApiProblem => [$e->status, $e->problemCode, $e->getMessage(), $e->detail, $e->errors],
            $e instanceof ValidationException => [422, 'validation.failed', 'The given data was invalid.', null, $e->errors()],
            $e instanceof AuthenticationException => [401, 'auth.unauthenticated', 'Authentication is required.', null, []],
            $e instanceof AccessDenied => $e->decision->outcome === Outcome::NeedsStepUp
                ? [403, 'permission.step_up_required', 'Confirm your password to continue.', null, []]
                : [403, 'permission.denied', 'You do not have permission for this.', $e->permission, []],
            $e instanceof LimitReached => [409, 'plan.limit_reached', 'Your plan limit is reached.', $e->getMessage(), []],
            $e instanceof ImpersonationReadOnly => [403, 'impersonation.read_only', 'Support view is read-only.', $e->getMessage(), []],
            $e instanceof ReadOnlyMode => [403, 'saas.read_only', 'This ISP account is read-only.', $e->getMessage(), []],
            $e instanceof PermissionException => [409, 'permission.rule_violation', 'This change breaks a permission rule.', $e->getMessage(), []],
            $e instanceof ModelNotFoundException => [404, 'resource.not_found', 'Not found.', null, []],
            $e instanceof HttpExceptionInterface => [$e->getStatusCode(), $this->httpCode($e->getStatusCode()), $this->httpTitle($e->getStatusCode()), $e->getMessage() !== '' ? $e->getMessage() : null, []],
            default => [500, 'server.error', 'Something went wrong on our side.', null, []],
        };

        $body = array_filter([
            'type' => self::TYPE_BASE.$code,
            'title' => $title,
            'status' => $status,
            'code' => $code,
            'detail' => $detail,
            'errors' => $errors === [] ? null : $errors,
            'correlation_id' => $this->correlation->id(),
        ], fn ($v): bool => $v !== null);

        $headers = ['Content-Type' => 'application/problem+json', 'X-Correlation-Id' => $this->correlation->id()];
        if ($e instanceof HttpExceptionInterface) {
            $headers += $e->getHeaders();
        }

        return new JsonResponse($body, $status, $headers);
    }

    private function httpCode(int $status): string
    {
        return match ($status) {
            400 => 'request.bad',
            401 => 'auth.unauthenticated',
            403 => 'permission.denied',
            404 => 'resource.not_found',
            405 => 'request.method_not_allowed',
            409 => 'request.conflict',
            423 => 'resource.locked',
            429 => 'rate_limit.exceeded',
            default => $status >= 500 ? 'server.unavailable' : 'request.failed',
        };
    }

    private function httpTitle(int $status): string
    {
        return match ($status) {
            401 => 'Authentication is required.',
            403 => 'You do not have permission for this.',
            404 => 'Not found.',
            405 => 'Method not allowed.',
            429 => 'Too many requests.',
            default => $status >= 500 ? 'Service unavailable.' : 'The request failed.',
        };
    }
}
