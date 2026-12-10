<?php

declare(strict_types=1);

namespace App\Domain\Site;

use App\Domain\Core\Packages;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use App\Domain\Settings\ScopeType;
use App\Domain\Settings\SettingsResolver;
use App\Domain\Settings\SettingsService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Psr\Clock\ClockInterface;

/**
 * The ISP's public web page: its slogan, services and contacts, its logo, and the packages it chooses to show.
 * Everything here is meant to be read by anyone, so nothing private belongs in it.
 *
 * @phpstan-type Content array{published: bool, slogan: string, about: string, price_note: string, services: list<array{title: string, description: string}>, phone: string, whatsapp: string, email: string, address: string, hours: string, facebook: string, hidden_packages: list<int>, featured_package: int|null, areas: list<string>, local_links: list<array{title: string, url: string, kind: string}>, faqs: list<array{question: string, answer: string}>}
 */
final class SiteProfile
{
    private const PERMISSION = 'settings.ui_branding';

    public const LOGO_EXTENSIONS = ['png', 'jpg', 'jpeg', 'webp'];

    public const LOGO_MAX_KB = 1024;

    /** What a local (BDIX) server offers; the page groups the links by it. */
    public const LINK_KINDS = ['live_tv', 'movie', 'ftp', 'torrent', 'game', 'other'];

    private const DEFAULTS = [
        'published' => true,
        'slogan' => '',
        'about' => '',
        'price_note' => '',
        'services' => [],
        'phone' => '',
        'whatsapp' => '',
        'email' => '',
        'address' => '',
        'hours' => '',
        'facebook' => '',
        'hidden_packages' => [],
        'featured_package' => null,
        'areas' => [],
        'local_links' => [],
        'faqs' => [],
    ];

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly SettingsResolver $settings,
        private readonly SettingsService $settingsService,
        private readonly Packages $packages,
        private readonly ClockInterface $clock,
    ) {}

    /** @return Content */
    public function content(): array
    {
        $json = DB::connection('tenant')->table('site_profile')->where('id', 1)->value('content');
        $saved = is_string($json) ? json_decode($json, true) : null;

        /** @var Content */
        return array_merge(self::DEFAULTS, is_array($saved) ? array_intersect_key($saved, self::DEFAULTS) : []);
    }

    /**
     * What a visitor sees.
     *
     * @return array<string, mixed>
     */
    public function publicPage(): array
    {
        $content = $this->content();
        $hidden = $content['hidden_packages'];
        unset($content['hidden_packages']);
        $packages = array_values(array_filter($this->activePackages(), fn (array $p): bool => ! in_array($p['id'], $hidden, true)));
        // a highlighted package that was hidden or stopped selling is simply not highlighted
        if (! in_array($content['featured_package'], array_column($packages, 'id'), true)) {
            $content['featured_package'] = null;
        }

        return $content + ['packages' => $packages];
    }

    /** @return array<string, mixed> */
    public function editor(int $actorId): array
    {
        $this->authorizer->ensure($actorId, self::PERMISSION, readOnly: true);

        return [
            'content' => $this->content(),
            'packages' => $this->activePackages(),
            'display_name' => $this->settings->string('branding.display_name'),
            'accent' => $this->settings->string('branding.accent'),
            'logo_url' => $this->settings->string('branding.logo_url') ?: null,
        ];
    }

    /** @param array<string, mixed> $input already validated by the caller */
    public function save(int $actorId, array $input): void
    {
        $this->authorizer->ensure($actorId, self::PERMISSION);
        $content = $this->content();
        foreach (self::DEFAULTS as $key => $default) {
            if (! array_key_exists($key, $input)) {
                continue;
            }
            $content[$key] = match (true) {
                $key === 'published' => (bool) $input[$key],
                $key === 'services' => $this->services((array) $input[$key]),
                $key === 'hidden_packages' => array_values(array_unique(array_map('intval', (array) $input[$key]))),
                $key === 'featured_package' => $input[$key] === null || $input[$key] === '' ? null : (int) $input[$key],
                $key === 'areas' => $this->areas((array) $input[$key]),
                $key === 'local_links' => $this->localLinks((array) $input[$key]),
                $key === 'faqs' => $this->faqs((array) $input[$key]),
                default => trim((string) ($input[$key] ?? '')),
            };
        }
        $this->write($actorId, ['content' => json_encode($content, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
        $this->audit->record($actorId, 'site.updated', 'allowed', 'site', 1);
    }

    /** The name and colour are ordinary branding settings (the staff screens use them too). */
    public function brand(int $actorId, string $displayName, string $accent): void
    {
        $this->authorizer->ensure($actorId, self::PERMISSION);
        foreach (['branding.display_name' => trim($displayName), 'branding.accent' => $accent] as $key => $value) {
            if ($this->settings->string($key) !== $value) {
                $this->settingsService->set($key, ScopeType::Tenant, ScopeType::TENANT_ID, $value, null, $actorId);
                $this->audit->record($actorId, 'setting.changed', 'allowed', 'setting', null, meta: ['key' => $key]);
            }
        }
    }

    public function uploadLogo(int $actorId, UploadedFile $file): void
    {
        $this->authorizer->ensure($actorId, self::PERMISSION);
        // the type is read from the bytes, not the file name; SVG is left out because it can carry scripts
        $extension = (string) $file->guessExtension();
        if (! in_array($extension, self::LOGO_EXTENSIONS, true) || $file->getSize() > self::LOGO_MAX_KB * 1024) {
            throw new PermissionException('Upload a PNG, JPG or WEBP logo of at most 1 MB.');
        }
        $old = $this->logoPath();
        $path = $file->storeAs('site', 'logo-'.Str::lower(Str::random(12)).'.'.$extension, 'tenant');
        if ($path === false) {
            throw new PermissionException('The file could not be saved.');
        }
        $this->write($actorId, ['logo_path' => $path]);
        $this->settingsService->set('branding.logo_url', ScopeType::Tenant, ScopeType::TENANT_ID, '/site/logo?v='.Str::between($path, 'logo-', '.'), null, $actorId);
        if ($old !== null && $old !== $path) {
            Storage::disk('tenant')->delete($old);
        }
        $this->audit->record($actorId, 'site.logo_uploaded', 'allowed', 'site', 1);
    }

    public function removeLogo(int $actorId): void
    {
        $this->authorizer->ensure($actorId, self::PERMISSION);
        $old = $this->logoPath();
        $this->write($actorId, ['logo_path' => null]);
        $this->settingsService->set('branding.logo_url', ScopeType::Tenant, ScopeType::TENANT_ID, '', null, $actorId);
        if ($old !== null) {
            Storage::disk('tenant')->delete($old);
        }
        $this->audit->record($actorId, 'site.logo_removed', 'allowed', 'site', 1);
    }

    /** The uploaded logo on disk, or null. */
    public function logoFile(): ?string
    {
        $path = $this->logoPath();

        return $path !== null && Storage::disk('tenant')->exists($path) ? Storage::disk('tenant')->path($path) : null;
    }

    private function logoPath(): ?string
    {
        $path = DB::connection('tenant')->table('site_profile')->where('id', 1)->value('logo_path');

        return is_string($path) ? $path : null;
    }

    /** @param array<string, mixed> $values */
    private function write(int $actorId, array $values): void
    {
        $table = DB::connection('tenant')->table('site_profile');
        $values += ['updated_by' => $actorId, 'updated_at' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')];
        $table->insertOrIgnore(['id' => 1, 'content' => json_encode(self::DEFAULTS, JSON_THROW_ON_ERROR), 'updated_at' => $values['updated_at']]);
        $table->where('id', 1)->update($values);
    }

    /**
     * @param  array<array-key, mixed>  $rows
     * @return list<array{title: string, description: string}>
     */
    private function services(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $title = trim((string) (is_array($row) ? ($row['title'] ?? '') : ''));
            if ($title !== '') {
                $out[] = ['title' => $title, 'description' => trim((string) ($row['description'] ?? ''))];
            }
        }

        return $out;
    }

    /**
     * @param  array<array-key, mixed>  $rows
     * @return list<string>
     */
    private function areas(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $name = trim(is_scalar($row) ? (string) $row : '');
            if ($name !== '' && ! in_array($name, $out, true)) {
                $out[] = $name;
            }
        }

        return $out;
    }

    /**
     * @param  array<array-key, mixed>  $rows
     * @return list<array{title: string, url: string, kind: string}>
     */
    private function localLinks(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $title = trim((string) ($row['title'] ?? ''));
            $url = trim((string) ($row['url'] ?? ''));
            if ($title !== '' && $url !== '') {
                $kind = (string) ($row['kind'] ?? 'other');
                $out[] = ['title' => $title, 'url' => $url, 'kind' => in_array($kind, self::LINK_KINDS, true) ? $kind : 'other'];
            }
        }

        return $out;
    }

    /**
     * @param  array<array-key, mixed>  $rows
     * @return list<array{question: string, answer: string}>
     */
    private function faqs(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $question = trim((string) (is_array($row) ? ($row['question'] ?? '') : ''));
            $answer = trim((string) (is_array($row) ? ($row['answer'] ?? '') : ''));
            if ($question !== '' && $answer !== '') {
                $out[] = ['question' => $question, 'answer' => $answer];
            }
        }

        return $out;
    }

    /**
     * Packages on sale, at today's price.
     *
     * @return list<array{id: int, name: string, type: string, speed_down_kbps: int, speed_up_kbps: int, price_minor: int, validity_days: int|null}>
     */
    private function activePackages(): array
    {
        $today = $this->settings->today()->toDateString();
        $out = [];
        foreach (DB::connection('tenant')->table('packages')->whereNull('deleted_at')->where('is_active', true)->orderBy('type')->orderBy('speed_down_kbps')->get() as $p) {
            try {
                $price = $this->packages->priceOn((int) $p->id, $today);
            } catch (PermissionException) {
                $price = (int) $p->price_minor;
            }
            $out[] = [
                'id' => (int) $p->id, 'name' => (string) $p->name, 'type' => (string) $p->type,
                'speed_down_kbps' => (int) $p->speed_down_kbps, 'speed_up_kbps' => (int) $p->speed_up_kbps,
                'price_minor' => $price, 'validity_days' => $p->validity_days === null ? null : (int) $p->validity_days,
            ];
        }

        return $out;
    }
}
