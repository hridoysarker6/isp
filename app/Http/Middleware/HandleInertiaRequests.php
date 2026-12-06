<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /** @var string */
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            // The ISP this page belongs to; null on central pages.
            'tenant' => function (): ?array {
                $current = app(TenantContext::class)->currentOrNull();

                return $current === null ? null : [
                    'name' => (string) Tenant::query()->whereKey($current->id)->value('name'),
                    'slug' => $current->slug,
                ];
            },
            // Lazy: the guard reads the tenant DB, which only has a context once the route middleware ran.
            'auth' => [
                'user' => fn () => ($u = $request->user()) === null ? null : ['id' => $u->getAuthIdentifier(), 'name' => $u->name, 'email' => $u->email],
            ],
        ];
    }
}
