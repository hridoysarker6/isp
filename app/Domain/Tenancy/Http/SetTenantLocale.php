<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Http;

use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Each ISP has its own language and timezone (Bangla by default, Dhaka time). Stored times stay UTC;
 * this only decides how they are shown. The profile is kept on the request for the page props.
 */
final class SetTenantLocale
{
    public const SUPPORTED = ['bn', 'en'];

    /** The browser's own choice (the language switch); it beats the ISP's default. */
    public const COOKIE = 'isp_lang';

    public function __construct(private readonly TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->context->has()) {
            $row = Tenant::query()->whereKey($this->context->current()->id)->firstOrFail(['name', 'locale', 'timezone']);
            $default = in_array($row->locale, self::SUPPORTED, true) ? (string) $row->locale : 'bn';
            $own = $request->cookie(self::COOKIE);
            $locale = is_string($own) && in_array($own, self::SUPPORTED, true) ? $own : $default;
            app()->setLocale($locale);
            $request->attributes->set('tenant_profile', [
                'name' => (string) $row->name, 'locale' => $locale, 'timezone' => (string) ($row->timezone ?: 'Asia/Dhaka'),
            ]);
        }

        return $next($request);
    }
}
