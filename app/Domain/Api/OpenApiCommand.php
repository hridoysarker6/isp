<?php

declare(strict_types=1);

namespace App\Domain\Api;

use Illuminate\Console\Command;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;

/** Builds the OpenAPI document from the registered /api/v1 routes, so docs cannot drift from code. */
final class OpenApiCommand extends Command
{
    protected $signature = 'api:openapi {--check : Fail if docs/openapi.json is out of date} {--path=docs/openapi.json}';

    protected $description = 'Generate (or check) the OpenAPI document of the staff API';

    public function handle(Router $router): int
    {
        $json = json_encode($this->document($router), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        $path = base_path((string) $this->option('path'));

        if ($this->option('check')) {
            if (! is_file($path) || file_get_contents($path) !== $json) {
                $this->error('OpenAPI document is out of date; run php artisan api:openapi');

                return self::FAILURE;
            }
            $this->info('OpenAPI document is up to date.');

            return self::SUCCESS;
        }
        file_put_contents($path, $json);
        $this->info("Wrote {$path}");

        return self::SUCCESS;
    }

    /** @return array<string, mixed> */
    public function document(Router $router): array
    {
        $paths = [];
        foreach ($router->getRoutes()->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1')) {
                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $paths['/'.$route->uri()][strtolower($method)] = $this->operation($route, $method);
            }
        }
        ksort($paths);

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'ISP SaaS staff API', 'version' => '1.0.0'],
            'paths' => $paths,
            'components' => ['schemas' => ['Problem' => [
                'type' => 'object', 'required' => ['type', 'title', 'status', 'code'],
                'properties' => [
                    'type' => ['type' => 'string'], 'title' => ['type' => 'string'], 'status' => ['type' => 'integer'],
                    'code' => ['type' => 'string'], 'detail' => ['type' => 'string'],
                    'errors' => ['type' => 'object', 'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string']]],
                    'correlation_id' => ['type' => 'string'],
                ],
            ]]],
        ];
    }

    /** @return array<string, mixed> */
    private function operation(Route $route, string $method): array
    {
        $parameters = [];
        foreach ($route->parameterNames() as $name) {
            $parameters[] = ['name' => $name, 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']];
        }
        if ($method === 'GET' && ($route->defaults['paginated'] ?? false)) {
            $parameters[] = ['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => Cursor::MAX]];
            $parameters[] = ['name' => 'cursor', 'in' => 'query', 'schema' => ['type' => 'string']];
        }
        if (in_array('idempotent', $route->gatherMiddleware(), true)) {
            $parameters[] = ['name' => 'Idempotency-Key', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string', 'maxLength' => 120]];
        }
        $problem = ['content' => ['application/problem+json' => ['schema' => ['$ref' => '#/components/schemas/Problem']]]];

        return array_filter([
            'operationId' => $route->getName() ?? strtolower($method).'_'.str_replace(['/', '{', '}'], ['_', '', ''], $route->uri()),
            'parameters' => $parameters === [] ? null : $parameters,
            'responses' => [
                '200' => ['description' => 'OK'],
                '401' => ['description' => 'Not signed in'] + $problem,
                '403' => ['description' => 'No permission'] + $problem,
                '422' => ['description' => 'Validation failed'] + $problem,
                '429' => ['description' => 'Rate limit'] + $problem,
            ],
        ], fn ($v): bool => $v !== null);
    }
}
