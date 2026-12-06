<?php

declare(strict_types=1);

namespace App\Domain\Api\Http;

use App\Domain\Api\ApiProblem;
use App\Domain\Tenancy\TenantContext;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Same key + same body replays the first answer; same key + other body is refused; a request
 * still running is refused with 409. Failures (5xx, exceptions) free the key so the client can retry.
 */
final class Idempotent
{
    private const TTL_DAYS = 7;

    public function __construct(private readonly ClockInterface $clock, private readonly TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $key = trim((string) $request->header('Idempotency-Key', ''));
        if ($key === '' || strlen($key) > 120) {
            throw new ApiProblem(400, 'idempotency.key_required', 'An Idempotency-Key header (1-120 characters) is required.');
        }

        $db = DB::connection('tenant');
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $scope = hash('sha256', implode('|', [$this->context->current()->uuid, (string) $request->user()?->getAuthIdentifier(), $request->method(), $request->route()?->uri() ?? $request->path(), $key]));
        $hash = hash('sha256', $request->method().'|'.$request->path().'|'.$request->getContent().'|'.json_encode($request->post(), JSON_THROW_ON_ERROR));

        $db->table('idempotency_keys')->where('expires_at', '<', $now->format('Y-m-d H:i:s'))->delete();

        try {
            $db->table('idempotency_keys')->insert([
                'scope_key' => $scope, 'request_hash' => $hash, 'status' => 'in_progress',
                'expires_at' => $now->modify('+'.self::TTL_DAYS.' days')->format('Y-m-d H:i:s'), 'created_at' => $now->format('Y-m-d H:i:s'),
            ]);
        } catch (UniqueConstraintViolationException) {
            return $this->replay($scope, $hash);
        }

        try {
            $response = $next($request);
        } catch (Throwable $e) {
            $db->table('idempotency_keys')->where('scope_key', $scope)->delete();
            throw $e;
        }

        if ($response->getStatusCode() >= 500) {
            $db->table('idempotency_keys')->where('scope_key', $scope)->delete();

            return $response;
        }
        $db->table('idempotency_keys')->where('scope_key', $scope)->update([
            'status' => 'completed', 'response_status' => $response->getStatusCode(),
            'response_type' => (string) $response->headers->get('Content-Type', 'application/json'),
            'response_body' => (string) $response->getContent(),
        ]);

        return $response;
    }

    private function replay(string $scope, string $hash): Response
    {
        $row = DB::connection('tenant')->table('idempotency_keys')->where('scope_key', $scope)->first();
        if ($row === null) {
            throw new ApiProblem(409, 'idempotency.in_progress', 'Try again in a moment.');
        }
        if ($row->request_hash !== $hash) {
            throw new ApiProblem(422, 'idempotency.key_reuse', 'This Idempotency-Key was already used with a different request.');
        }
        if ($row->status !== 'completed') {
            throw new ApiProblem(409, 'idempotency.in_progress', 'The first request with this key is still running.');
        }

        return new \Illuminate\Http\Response((string) $row->response_body, (int) $row->response_status, [
            'Content-Type' => (string) $row->response_type, 'Idempotent-Replayed' => 'true',
        ]);
    }
}
