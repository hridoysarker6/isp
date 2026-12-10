<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Network\Drivers\FakeDriver;
use App\Domain\Network\NetworkDriver;
use App\Domain\Platform\PlatformUser;
use App\Domain\Saas\SaasPlan;
use App\Domain\Saas\SaasSubscription;
use App\Domain\Saas\SubscriptionService;
use App\Domain\Site\SiteProfile;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\Demo\IspStory;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Psr\Clock\ClockInterface;
use RuntimeException;
use Symfony\Component\Clock\MockClock;

/**
 * Demo data for a developer machine: four ISPs in different subscription states, one of them with a few months of
 * history, plus ISP applications and platform staff. Every login gets the password "password", so this refuses
 * to run anywhere but local and testing.
 *
 * Run with `php artisan demo:seed` (add `--fresh` to rebuild the four demo ISPs). See docs/demo-data.md.
 */
class DemoSeeder extends Seeder
{
    public const PASSWORD = 'password';

    /** slug => [name, plan] */
    public const ISPS = [
        'padma' => ['Padma Link Online', 'business'],
        'meghna' => ['Meghna Net', 'starter'],
        'surma' => ['Surma Broadband', 'growth'],
        'teesta' => ['Teesta Online', 'starter'],
    ];

    private MockClock $clock;

    public bool $fresh = false;

    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('DemoSeeder sets every password to "password": it only runs in the local or testing environment.');
        }
        // everything happens in this process, on a clock we can move, with a router that is not there
        config(['queue.default' => 'sync', 'cache.default' => 'array', 'mail.default' => 'array']);
        $this->clock = new MockClock('now', new \DateTimeZone('UTC'));
        $today = CarbonImmutable::instance($this->clock->now())->setTimezone('Asia/Dhaka')->startOfDay();
        app()->instance(ClockInterface::class, $this->clock);
        app()->instance(NetworkDriver::class, new FakeDriver);

        try {
            if ($this->fresh) {
                $this->drop();
            }
            $plans = $this->plans();
            $staff = $this->platformStaff();
            $this->isps($plans, $today, (int) $staff->id);
            $this->websites($today);
            $this->applications($today, (int) $staff->id);
        } finally {
            $this->setNow(null);
        }
        $this->resetPasswords();
        $this->command?->info('Demo data ready. Every login uses the password "password" (see docs/demo-data.md).');
    }

    /** Moves the app's idea of "now" to this moment (null: back to real time). */
    private function setNow(?CarbonImmutable $at): void
    {
        if ($at !== null) {
            $this->clock->modify($at->utc()->format('Y-m-d H:i:s'));
        }
        Carbon::setTestNow($at);
        CarbonImmutable::setTestNow($at);
    }

    /** @return array<string, SaasPlan> */
    private function plans(): array
    {
        $out = [];
        foreach ([
            ['starter', 'Starter', 500_000, 200, ['staff' => 10, 'routers' => 2]],
            ['growth', 'Growth', 1_200_000, 1000, ['staff' => 25, 'routers' => 8]],
            ['business', 'Business', 2_500_000, 5000, ['staff' => 60, 'routers' => 30]],
        ] as [$code, $name, $price, $customers, $limits]) {
            $out[$code] = SaasPlan::query()->firstOrCreate(['code' => $code], [
                'name' => $name, 'price_minor' => $price, 'billing_period' => 'monthly', 'included_customers' => $customers, 'limits' => $limits, 'is_active' => true,
            ]);
        }

        return $out;
    }

    private function platformStaff(): PlatformUser
    {
        $owner = null;
        foreach (['owner' => ['admin@isp.test', 'Platform Owner'], 'support' => ['support@isp.test', 'Sadia Support'],
            'billing' => ['billing@isp.test', 'Bashir Billing'], 'devops' => ['devops@isp.test', 'Dipu DevOps']] as $role => [$email, $name]) {
            $user = PlatformUser::query()->where('email', $email)->first();
            if ($user === null) {
                $user = new PlatformUser;
                $user->forceFill(['name' => $name, 'email' => $email, 'password' => Hash::make(self::PASSWORD), 'role' => $role, 'status' => 'active'])->save();
            }
            $owner ??= $user;
        }

        return $owner;
    }

    /** @param array<string, SaasPlan> $plans */
    private function isps(array $plans, CarbonImmutable $today, int $platformUserId): void
    {
        $start = $today->startOfMonth()->subMonthsNoOverflow(3)->setTime(10, 0);
        $subscriptions = app(SubscriptionService::class);

        foreach (self::ISPS as $slug => [$name, $planCode]) {
            if (Tenant::query()->where('slug', $slug)->exists()) {
                $this->command?->warn("{$slug}: already there, left as it is (use --fresh to rebuild).");

                continue;
            }
            $this->command?->info("{$slug}: building {$name}…");
            $born = match ($slug) {
                'padma' => $start,
                'meghna' => $today->subDays(5)->setTime(10, 0),
                default => $today->subDays(75)->setTime(10, 0),
            };
            $this->setNow($born);
            $tenant = app(TenantRegistrar::class)->register($name, $slug,
                new ProvisioningInput(Str::before($name, ' ').' Owner', "owner@{$slug}.isp.test", Hash::make(self::PASSWORD)))->refresh();
            $sub = $subscriptions->start($tenant, $plans[$planCode]);

            // what each ISP's subscription looks like today
            if ($slug === 'padma') {
                foreach ([13, 44, 74] as $i => $day) {
                    $this->setNow($start->addDays($day));
                    $subscriptions->recordPayment($sub->refresh(), (int) $plans[$planCode]->price_minor, ['bkash', 'bank', 'bank'][$i], 'PDM-'.(1001 + $i), 1, $platformUserId);
                }
                $this->setNow($start);
            } elseif ($slug === 'surma') { // paid, then the period ran out three days ago: past due, still in grace
                $subscriptions->recordPayment($sub, (int) $plans[$planCode]->price_minor, 'bank', 'SRM-77', 1, $platformUserId, until: $today->subDays(3));
            } elseif ($slug === 'teesta') { // never paid after the trial: read only
                $subscriptions->recordPayment($sub, (int) $plans[$planCode]->price_minor, 'cash', 'TST-12', 1, $platformUserId, until: $today->subDays(30));
            }

            // the story fills the ISP before it is marked read only
            $story = new IspStory($tenant, $this->clock, fn (CarbonImmutable $at) => $this->setNow($at), $today, self::PASSWORD);
            app(TenantContext::class)->run($tenant->toCurrent(), fn () => $slug === 'padma' ? $story->full($born) : $story->small($born, $slug === 'meghna' ? 4 : 8));

            $this->setNow($today->setTime(10, 0));
            $subscriptions->evaluate(SaasSubscription::query()->findOrFail($sub->id));
        }
        $this->setNow($today->setTime(10, 0));
        \Artisan::call('saas:snapshot');
    }

    /** Text for each demo ISP's public page. One that already has a page keeps it. */
    private function websites(CarbonImmutable $today): void
    {
        $this->setNow($today->setTime(10, 0));
        foreach ([
            'padma' => ['পদ্মা লিংক — ঘরে ঘরে দ্রুত ইন্টারনেট', 'teal', 'মিরপুর ও পল্লবী'],
            'meghna' => ['সংযোগ থাকুক সবসময়', 'blue', 'নারায়ণগঞ্জ'],
            'surma' => ['সিলেটের নিজের ব্রডব্যান্ড', 'green', 'সিলেট'],
            'teesta' => ['উত্তরের ঘরে ঘরে ফাইবার', 'orange', 'রংপুর'],
        ] as $slug => [$slogan, $accent, $area]) {
            $tenant = Tenant::query()->where('slug', $slug)->first();
            if ($tenant === null) {
                continue;
            }
            app(TenantContext::class)->run($tenant->toCurrent(), function () use ($slug, $slogan, $accent, $area): void {
                if (DB::connection('tenant')->table('site_profile')->exists()) {
                    return;
                }
                $owner = (int) DB::connection('tenant')->table('users')->where('email', "owner@{$slug}.isp.test")->value('id');
                $site = app(SiteProfile::class);
                $site->save($owner, [
                    'slogan' => $slogan,
                    'about' => "{$area} এলাকায় আমরা ফাইবার অপটিক ব্রডব্যান্ড সংযোগ দিই। বাসা, দোকান ও অফিস — সবার জন্য আলাদা প্যাকেজ আছে।",
                    'price_note' => 'নতুন সংযোগের খরচ আলাদা। বিস্তারিত জানতে ফোন করুন।',
                    'services' => [
                        ['title' => 'ফাইবার সংযোগ', 'description' => 'ঘর পর্যন্ত অপটিক্যাল ফাইবার (FTTH)।'],
                        ['title' => '২৪/৭ সাপোর্ট', 'description' => 'যেকোনো সমস্যায় ফোন বা WhatsApp করুন।'],
                        ['title' => 'BDIX ও FTP সার্ভার', 'description' => 'দেশি সাইট ও ডাউনলোডে বেশি speed।'],
                        ['title' => 'অনলাইনে বিল', 'description' => 'bKash, Nagad বা Rocket দিয়ে ঘরে বসেই বিল দিন।'],
                        ['title' => 'অফিস ও কর্পোরেট লাইন', 'description' => 'Static IP সহ অফিসের জন্য আলাদা সংযোগ।'],
                    ],
                    'phone' => '01700000000',
                    'whatsapp' => '01700000000',
                    'email' => "info@{$slug}.isp.test",
                    'address' => "প্রধান সড়ক, {$area}",
                    'hours' => 'শনি–বৃহস্পতি, সকাল ৯টা – রাত ৯টা',
                ]);
                $site->brand($owner, '', $accent);
            });
        }
        $this->websiteExtras();
    }

    /**
     * Areas, local (BDIX) servers, common questions and a highlighted package for Padma's page.
     * A page that already lists areas keeps what it has, so this can run on an existing demo too.
     */
    public function websiteExtras(): void
    {
        $tenant = Tenant::query()->where('slug', 'padma')->first();
        if ($tenant === null) {
            return;
        }
        app(TenantContext::class)->run($tenant->toCurrent(), function (): void {
            $site = app(SiteProfile::class);
            if ($site->content()['areas'] !== []) {
                return;
            }
            $owner = (int) DB::connection('tenant')->table('users')->where('email', 'owner@padma.isp.test')->value('id');
            $featured = DB::connection('tenant')->table('packages')->whereNull('deleted_at')->where('is_active', true)->where('name', 'Home 20 Mbps')->value('id');
            $site->save($owner, [
                'featured_package' => $featured === null ? null : (int) $featured,
                'areas' => ['মিরপুর 1', 'মিরপুর 2', 'মিরপুর 10', 'মিরপুর 11', 'মিরপুর 12', 'পল্লবী', 'কাজীপাড়া', 'শেওড়াপাড়া', 'রূপনগর', 'কালশী'],
                'local_links' => [
                    ['title' => 'Padma TV', 'url' => 'http://tv.padma.isp.test', 'kind' => 'live_tv'],
                    ['title' => 'Sports Live', 'url' => 'http://10.16.100.5:8080', 'kind' => 'live_tv'],
                    ['title' => 'Padma Movies', 'url' => 'http://movie.padma.isp.test', 'kind' => 'movie'],
                    ['title' => 'Padma FTP', 'url' => 'http://ftp.padma.isp.test', 'kind' => 'ftp'],
                    ['title' => 'Torrent Mirror', 'url' => 'http://10.16.100.9', 'kind' => 'torrent'],
                    ['title' => 'Game Server', 'url' => 'http://game.padma.isp.test', 'kind' => 'game'],
                ],
                'faqs' => [
                    ['question' => 'নতুন সংযোগ পেতে কত দিন লাগে?', 'answer' => 'আপনার এলাকায় লাইন থাকলে সাধারণত 24 থেকে 48 ঘণ্টার মধ্যে সংযোগ দিই।'],
                    ['question' => 'বিল কীভাবে দেব?', 'answer' => 'bKash, Nagad বা অফিসে নগদে দিতে পারেন। পাঠানোর সময় রেফারেন্সে আপনার কাস্টমার ID লিখুন।'],
                    ['question' => 'লাইন বন্ধ হলে কী করব?', 'answer' => 'আগে রাউটার একবার বন্ধ করে আবার চালু করুন। তাতেও না হলে কাস্টমার ID দিয়ে ফোন বা WhatsApp করুন।'],
                    ['question' => 'BDIX সার্ভার কি সব প্যাকেজে চলে?', 'answer' => 'হ্যাঁ, আমাদের যেকোনো সংযোগ থেকে BDIX সার্ভার পুরো গতিতে খোলে।'],
                ],
            ]);
        });
    }

    private function applications(CarbonImmutable $today, int $platformUserId): void
    {
        $this->setNow($today->setTime(10, 0));
        foreach ([
            ['karnaphuli', 'Karnaphuli Cable & Net', 'Mizanur Rahman', 'pending_review', null],
            ['jamuna-fiber', 'Jamuna Fiber', 'Nasrin Akter', 'pending_review', null],
            ['gorai', 'Gorai Online', 'Sohel Rana', 'pending_email', null],
            ['rupsha', 'Rupsha Net', 'Abdul Karim', 'rejected', 'No trade licence was given.'],
        ] as $i => [$slug, $name, $owner, $status, $reason]) {
            if (DB::connection('central')->table('tenant_applications')->where('slug', $slug)->exists()) {
                continue;
            }
            DB::connection('central')->table('tenant_applications')->insert([
                'uuid' => (string) Str::uuid(), 'isp_name' => $name, 'slug' => $slug, 'owner_name' => $owner, 'owner_phone' => '0170000090'.$i,
                'owner_email' => "owner@{$slug}.isp.test", 'password_hash' => Hash::make(self::PASSWORD), 'status' => $status,
                'email_token_hash' => hash('sha256', Str::random(48)), 'reject_reason' => $reason,
                'reviewed_by' => $status === 'rejected' ? $platformUserId : null, 'reviewed_at' => $status === 'rejected' ? now()->utc() : null,
                'created_at' => now()->utc()->subDays(4 - $i), 'updated_at' => now()->utc()->subDays(4 - $i),
            ]);
        }
    }

    /** Throws away the four demo ISPs (databases, database users and central rows). Nothing else is touched. */
    private function drop(): void
    {
        $central = DB::connection('central');
        foreach (array_keys(self::ISPS) as $slug) {
            $tenant = Tenant::query()->where('slug', $slug)->first();
            if ($tenant === null) {
                continue;
            }
            $central->statement('DROP DATABASE IF EXISTS `'.$tenant->db_name.'`');
            $central->statement("DROP USER IF EXISTS '{$tenant->db_user}'@'".config('tenancy.db_user_host')."'");
            $central->table('tenants')->where('id', $tenant->id)->delete();
        }
    }

    /** Every login on this machine, demo or not, gets the same password. */
    private function resetPasswords(): void
    {
        $hash = Hash::make(self::PASSWORD);
        DB::connection('central')->table('platform_users')->update(['password' => $hash]);
        foreach (Tenant::query()->whereIn('status', ['trial', 'active', 'readonly', 'suspended'])->get() as $tenant) {
            app(TenantContext::class)->run($tenant->toCurrent(), fn () => DB::connection('tenant')->table('users')->update(['password' => $hash, 'must_change_password' => false]));
        }
    }
}
