<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Settings\SettingsCatalog;
use App\Domain\Site\SiteProfile;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class WebsiteController extends Controller
{
    public function __construct(private readonly SiteProfile $site, private readonly SettingsCatalog $catalog) {}

    public function index(Request $request): Response
    {
        return Inertia::render('admin/Website', $this->site->editor($this->actor($request)) + ['accents' => $this->catalog->get('branding.accent')->options]);
    }

    public function update(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'published' => ['required', 'boolean'],
            'display_name' => ['nullable', 'string', 'max:80'],
            'accent' => ['required', Rule::in($this->catalog->get('branding.accent')->options)],
            'slogan' => ['nullable', 'string', 'max:120'],
            'about' => ['nullable', 'string', 'max:1500'],
            'price_note' => ['nullable', 'string', 'max:200'],
            'services' => ['present', 'array', 'max:12'],
            'services.*.title' => ['nullable', 'string', 'max:80'],
            'services.*.description' => ['nullable', 'string', 'max:300'],
            'phone' => ['nullable', 'string', 'max:40'],
            'whatsapp' => ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9 -]+$/'],
            'email' => ['nullable', 'email', 'max:120'],
            'address' => ['nullable', 'string', 'max:250'],
            'hours' => ['nullable', 'string', 'max:100'],
            'facebook' => ['nullable', 'url:http,https', 'max:200'],
            'hidden_packages' => ['present', 'array'],
            'hidden_packages.*' => ['integer'],
            'featured_package' => ['nullable', 'integer'],
            'areas' => ['sometimes', 'array', 'max:60'],
            'areas.*' => ['nullable', 'string', 'max:60'],
            'local_links' => ['sometimes', 'array', 'max:24'],
            'local_links.*.title' => ['nullable', 'string', 'max:60'],
            // only web addresses: a javascript: or file: link must not reach visitors
            'local_links.*.url' => ['nullable', 'url:http,https', 'max:200'],
            'local_links.*.kind' => ['required', Rule::in(SiteProfile::LINK_KINDS)],
            'faqs' => ['sometimes', 'array', 'max:12'],
            'faqs.*.question' => ['nullable', 'string', 'max:150'],
            'faqs.*.answer' => ['nullable', 'string', 'max:600'],
        ]);
        $actor = $this->actor($request);
        $this->site->save($actor, $d);
        $this->site->brand($actor, (string) ($d['display_name'] ?? ''), $d['accent']);

        return back()->with('status', 'Saved.');
    }

    public function logo(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'logo' => ['required', 'file', 'mimes:'.implode(',', SiteProfile::LOGO_EXTENSIONS), 'max:'.SiteProfile::LOGO_MAX_KB, 'dimensions:max_width=4000,max_height=4000'],
        ]);
        $this->site->uploadLogo($this->actor($request), $d['logo']);

        return back()->with('status', 'Saved.');
    }

    public function removeLogo(Request $request): RedirectResponse
    {
        $this->site->removeLogo($this->actor($request));

        return back()->with('status', 'Saved.');
    }

    private function actor(Request $request): int
    {
        return (int) $request->user()?->getAuthIdentifier();
    }
}
