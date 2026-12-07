<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Site\SiteProfile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** The ISP's public face: no login. */
class SiteController extends Controller
{
    public function __construct(private readonly SiteProfile $site) {}

    public function show(Request $request): Response|RedirectResponse
    {
        $page = $this->site->publicPage();
        // an ISP that switched its page off keeps the old behaviour: straight to the staff screens
        if (! $page['published']) {
            return redirect()->route('dashboard');
        }

        return Inertia::render('site/Landing', ['site' => $page, 'signedIn' => $request->user() !== null]);
    }

    public function logo(): BinaryFileResponse
    {
        $file = $this->site->logoFile();
        abort_if($file === null, 404);

        // the address carries a new ?v= for every upload, so it may be cached for a long time
        return response()->file($file, ['Cache-Control' => 'public, max-age=604800', 'X-Content-Type-Options' => 'nosniff']);
    }
}
