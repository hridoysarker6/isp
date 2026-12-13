<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Auth\TenantUser;
use App\Domain\Permissions\PermissionMatrix;
use App\Domain\Permissions\PermissionResolver;
use App\Domain\Platform\Http\ImpersonationGuard;
use App\Domain\Platform\PlatformGate;
use App\Domain\Platform\PlatformUser;
use App\Domain\Settings\SettingsResolver;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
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
        $context = app(TenantContext::class);
        // Share runs before the route middleware does, so every value that depends on the ISP is read lazily.
        $profileOf = fn (): ?array => self::profile($request);

        return [
            ...parent::share($request),
            // Messages thrown deep in the domain are written in English; they are shown in the reader's language here,
            // lazily, because the language is only known once the route middleware has run.
            'errors' => Inertia::always(fn (): object => self::translated($this->resolveValidationErrors($request))),
            'name' => config('app.name'),
            // The ISP this page belongs to; null on central pages.
            'tenant' => fn (): ?array => ($profile = $profileOf()) === null || ! $context->has() ? null : ['name' => $profile['name'], 'slug' => $context->current()->slug],
            // Lazy: the guard reads the tenant DB, which only has a context once the route middleware ran.
            'auth' => [
                'user' => function () use ($request): ?array {
                    $u = $request->routeIs('central.*') ? Auth::guard('platform')->user() : $request->user();

                    return $u === null ? null : ['id' => $u->getAuthIdentifier(), 'name' => $u->name, 'email' => $u->email, 'phone' => $u->getAttribute('phone')];
                },
            ],
            // What this person may do at all; the menu hides the rest (the server still enforces every action).
            'permissions' => function () use ($request, $context): array {
                if ($request->routeIs('central.*')) {
                    $staff = Auth::guard('platform')->user();

                    return $staff instanceof PlatformUser ? PlatformGate::permissionsFor($staff->role) : [];
                }
                $u = $request->user();
                if (! $u instanceof TenantUser || ! $context->has()) {
                    return [];
                }
                $resolver = app(PermissionResolver::class);
                $id = (int) $u->getAuthIdentifier();

                return array_values(array_filter(PermissionMatrix::permissions(), fn (string $p): bool => $resolver->check($id, $p, readOnly: true)->allowed()));
            },
            // The ISP's own look (white-label foundation): accent colour, logo, display name.
            'branding' => function () use ($context): ?array {
                if (! $context->has()) {
                    return null;
                }
                $settings = app(SettingsResolver::class);

                return [
                    'accent' => $settings->string('branding.accent'),
                    'logo_url' => $settings->string('branding.logo_url') ?: null,
                    'display_name' => $settings->string('branding.display_name') ?: null,
                ];
            },
            // One-shot message from the last action (e.g. "Connected to router").
            'flash' => fn (): ?string => $request->hasSession() && is_string($status = $request->session()->get('status')) ? (string) __($status) : null,
            // Language, timezone and digits of this ISP.
            'locale' => fn (): string => $profileOf()['locale'] ?? 'en',
            'timezone' => fn (): string => $profileOf()['timezone'] ?? 'Asia/Dhaka',
            // Someone who picked English for themselves gets 0-9 digits whatever the ISP's default is.
            'numerals' => fn (): string => $context->has() && $request->cookie('isp_lang') !== 'en' ? app(SettingsResolver::class)->string('ui.numerals') : 'en',
            'translations' => fn (): array => self::translations($profileOf()['locale'] ?? 'en'),
            // Set while support staff view an ISP: the page shows a banner and a way out.
            'impersonating' => fn (): ?array => $request->hasSession() && is_array($s = $request->session()->get(ImpersonationGuard::SESSION_KEY))
                ? ['expires_at' => $s['expires_at']] : null,
        ];
    }

    private static function translated(mixed $value): mixed
    {
        if (is_string($value)) {
            return __($value);
        }
        if (is_array($value)) {
            return array_map(self::translated(...), $value);
        }
        if (is_object($value)) {
            return (object) array_map(self::translated(...), get_object_vars($value));
        }

        return $value;
    }

    /** @return array{name: string, locale: string, timezone: string}|null set by SetTenantLocale */
    private static function profile(Request $request): ?array
    {
        $profile = $request->attributes->get('tenant_profile');

        if (! is_array($profile)) {
            return null;
        }

        return [
            'name' => (string) ($profile['name'] ?? ''),
            'locale' => (string) ($profile['locale'] ?? 'bn'),
            'timezone' => (string) ($profile['timezone'] ?? 'Asia/Dhaka'),
        ];
    }

    /** @return array<string, string> */
    private static function translations(string $locale): array
    {
        $file = lang_path("{$locale}.json");
        if ($locale === 'en' || ! is_file($file)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($file), true);

        return is_array($data) ? $data : [];
    }
}
