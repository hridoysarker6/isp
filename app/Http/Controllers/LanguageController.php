<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Tenancy\Http\SetTenantLocale;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * A person can read the screens in English or Bangla whatever the ISP's default is. The choice lives in
 * a cookie on that browser, so it works before sign-in too and never changes anyone else's screen.
 */
final class LanguageController
{
    public function __invoke(Request $request): RedirectResponse
    {
        $data = $request->validate(['locale' => ['required', 'in:'.implode(',', SetTenantLocale::SUPPORTED)]]);

        return back()->withCookie(cookie(SetTenantLocale::COOKIE, $data['locale'], 60 * 24 * 365));
    }
}
