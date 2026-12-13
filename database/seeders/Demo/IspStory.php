<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use App\Domain\Approvals\ApprovalDesk;
use App\Domain\Auth\Devices;
use App\Domain\Auth\TenantUser;
use App\Domain\Auth\UserAdministration;
use App\Domain\Billing\Discounts;
use App\Domain\Billing\InvoiceService;
use App\Domain\Collector\CollectorApp;
use App\Domain\Collector\Collectors;
use App\Domain\Core\CustomerExtras;
use App\Domain\Core\Customers;
use App\Domain\Core\OrgStructure;
use App\Domain\Core\Packages;
use App\Domain\Core\TargetsAndDiscounts;
use App\Domain\Migration\ImportService;
use App\Domain\Network\Drivers\FakeDriver;
use App\Domain\Network\IpLog;
use App\Domain\Network\NetworkCommands;
use App\Domain\Network\NetworkDriver;
use App\Domain\Network\NetworkSync;
use App\Domain\Network\Reconciler;
use App\Domain\Network\Routers;
use App\Domain\Network\SessionMonitor;
use App\Domain\Payments\IncomingPayments;
use App\Domain\Payments\MoneyAccounts;
use App\Domain\Payments\PaymentService;
use App\Domain\Payments\TellerSessions;
use App\Domain\Permissions\ApprovalService;
use App\Domain\Permissions\StepUp;
use App\Domain\Reseller\ResellerLogins;
use App\Domain\Reseller\ResellerPortal;
use App\Domain\Reseller\Resellers;
use App\Domain\Reseller\ResellerWallet;
use App\Domain\Service\PackageChanges;
use App\Domain\Service\ServiceActions;
use App\Domain\Service\SuspensionSweep;
use App\Domain\Service\Tickets;
use App\Domain\Sms\Messaging;
use App\Domain\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Clock\MockClock;

/**
 * One ISP's demo history, written through the same services the screens use, so the ledger, receipts, audit log
 * and permissions all agree with each other. Call inside that ISP's tenant context.
 */
final class IspStory
{
    private const NAMES = ['Abdur Rahim', 'Fatema Begum', 'Kamal Hossain', 'Shirin Akter', 'Jahangir Alam', 'Nusrat Jahan', 'Rafiqul Islam', 'Sharmin Sultana', 'Monir Hossain', 'Taslima Khatun',
        'Anisur Rahman', 'Rokeya Parvin', 'Delwar Hossain', 'Sumaiya Islam', 'Habibur Rahman', 'Lutfun Nahar', 'Shahidul Haque', 'Mahmuda Khanam', 'Nazmul Huda', 'Farzana Yasmin',
        'রহিম উদ্দিন', 'সালমা খাতুন', 'করিম শেখ', 'আয়েশা সিদ্দিকা', 'Imran Kabir', 'Tahmina Rahman', 'Selim Reza', 'Parveen Sultana', 'Arif Chowdhury', 'Moushumi Das',
        'Subrata Roy', 'Dipak Saha', 'Anwar Parvez', 'Ruma Akter', 'Faruk Ahmed', 'Nargis Begum', 'Sajjad Karim', 'Bilkis Ara', 'Tanvir Hasan', 'Shapla Rani',
        'Golam Mostafa', 'Jesmin Nahar', 'Masud Rana', 'Hosne Ara', 'Zakir Hossain', 'Afroza Banu', 'Mizan Talukder', 'Rehana Pervin', 'Sohag Mia', 'Keya Chowdhury',
        'Biplob Sarkar', 'Munni Akhter', 'Ashraful Alam', 'Sabina Yeasmin', 'Enamul Haque', 'Popy Rani', 'Liton Das', 'Marufa Haque', 'Shamim Osman', 'Ritu Moni'];

    private const AREAS = ['House 12, Road 3, Mirpur-10', 'Block C, Pallabi', '45 East Kazipara', '9/2 Shewrapara', 'Lane 4, Monipur', 'Section 12, Mirpur', '27 Senpara Parbata', 'Block D, Rupnagar'];

    /** @var array<string, int> role code or login => user id */
    private array $users = [];

    /** @var array<string, int> package code => id */
    private array $packages = [];

    /** @var array<string, int> money account code => id */
    private array $accounts = [];

    /** @var list<int> */
    private array $pops = [];

    /** @var list<array{id: int, code: string, conn: int, conns: list<int>, habit: string, pays: string, type: string, price: int, phone: string, pppoe: string, router: ?int}> */
    private array $people = [];

    /** @var array<int, bool> invoice ids a "partial" customer already paid some of */
    private array $paidPart = [];

    /** @var list<int> */
    private array $routerIds = [];

    /** @var list<int> reseller lines that are renewed every month */
    private array $resellerLines = [];

    private int $owner;

    private int $serial = 0;

    private int $teller = 0;

    private int $tellerCash = 0;

    public function __construct(
        private readonly Tenant $tenant,
        private readonly MockClock $clock,
        private readonly Closure $setNow,
        private readonly CarbonImmutable $today,
        private readonly string $password,
    ) {
        if (! app()->environment('local', 'testing')) {
            throw new \RuntimeException('IspStory writes fake customers and payments: it only runs in the local or testing environment.');
        }
        mt_srand(crc32($tenant->slug));
    }

    /** A young ISP: a package or two, a handful of customers, their first invoices. */
    public function small(CarbonImmutable $start, int $count): void
    {
        $this->at($start);
        $this->setUp(false);
        $this->join($count, 'prepaid_invoice', ['prompt', 'prompt', 'late', 'defaulter']);
        for ($day = $start; $day->lte($this->today); $day = $day->addDay()) {
            $this->at($day);
            $this->billingDay();
        }
        $this->closeTeller();
        $this->ticket(0, 'Internet drops every evening', 'no_internet', 'high', null);
    }

    /** About three months of a working ISP, then one example of everything the screens can show. */
    public function full(CarbonImmutable $start): void
    {
        $this->at($start);
        $this->setUp(true);
        $this->join(34, 'prepaid_invoice', ['prompt', 'prompt', 'prompt', 'late', 'prompt', 'partial', 'advance']);
        $this->join(5, 'postpaid', ['late', 'prompt']);
        $this->join(8, 'recharge', ['prompt', 'prompt', 'prompt', 'defaulter']);
        $this->resellers();
        $this->collectors();
        $this->routers();

        $second = $start->addMonthsNoOverflow(1);
        $third = $start->addMonthsNoOverflow(2);
        for ($day = $start->addDay(); $day->lte($this->today); $day = $day->addDay()) {
            $this->at($day);
            if ($day->isSameDay($second->addDays(4))) {
                $this->join(5, 'prepaid_invoice', ['prompt', 'defaulter', 'defaulter'], 100_000);
            }
            if ($day->isSameDay($third->addDays(8))) {
                $this->join(4, 'prepaid_invoice', ['prompt', 'late'], 150_000);
                // a few good payers stop paying from here on: the suspension scenario
                foreach ([3, 9, 15, 21] as $i) {
                    $this->people[$i]['habit'] = 'stopped';
                }
            }
            if ($day->isSameDay($this->today->subDays(6))) {
                $this->join(3, 'prepaid_invoice', ['new'], 100_000);
            }
            if ($day->isSameDay($this->today->subDays(29))) {
                $this->join(2, 'recharge', ['prompt']);
            }
            $this->billingDay();
            $this->renewResellerLines($day);
            $this->serviceDay($day->gte($second));
            if ($day->dayOfWeekIso === 4 && $day->lt($this->today->subDays(7))) {
                $this->settleCollectors();
            }
        }
        $this->closeTeller();
        $this->at($this->today);
        $this->scenarios();
    }

    private function at(CarbonImmutable $day): void
    {
        $now = $day->setTimezone('Asia/Dhaka')->setTime(10, 0);
        // never ahead of the real clock: today's rows should not look like they are from the future
        ($this->setNow)($now->isFuture() && $now->isSameDay($this->today) ? $this->today->setTime(0, 30) : $now);
    }

    private function setUp(bool $full): void
    {
        $db = DB::connection('tenant');
        $this->owner = (int) $db->table('users')->orderBy('id')->value('id');
        $this->users['owner'] = $this->owner;
        $slug = $this->tenant->slug;

        $org = app(OrgStructure::class);
        $branch = $org->createBranch($this->owner, 'MIR', 'Mirpur Branch', 'Mirpur-10, Dhaka');
        $zones = [$org->createZone($this->owner, $branch, 'M10', 'Mirpur-10'), $org->createZone($this->owner, $branch, 'PAL', 'Pallabi')];
        $this->pops = [$org->createPop($this->owner, $zones[0], 'M10 Tower', 'Road 3'), $org->createPop($this->owner, $zones[0], 'Kazipara POP'), $org->createPop($this->owner, $zones[1], 'Pallabi POP')];
        if ($full) {
            $uttara = $org->createBranch($this->owner, 'UTT', 'Uttara Branch', 'Sector 7, Uttara');
            $this->pops[] = $org->createPop($this->owner, $org->createZone($this->owner, $uttara, 'S07', 'Sector 7'), 'Sector 7 POP');
        }

        $packages = app(Packages::class);
        foreach ([['HOME10', 'Home 10 Mbps', 10_000, 50_000], ['HOME20', 'Home 20 Mbps', 20_000, 80_000], ['HOME40', 'Home 40 Mbps', 40_000, 120_000], ['BIZ100', 'Business 100 Mbps', 100_000, 450_000]] as [$code, $name, $kbps, $price]) {
            $this->packages[$code] = $packages->create($this->owner, $code, $name, 'pppoe', $kbps, $kbps, $price, 30);
        }

        $money = app(MoneyAccounts::class);
        foreach ([['CASH1', 'Office counter', 'cash_drawer', null], ['BKASH1', 'bKash merchant', 'bkash', '01700000801'], ['NAGAD1', 'Nagad merchant', 'nagad', '01700000802'], ['BANK1', 'City Bank current a/c', 'bank', '1503-000-000-001']] as [$code, $name, $kind, $number]) {
            $this->accounts[$code] = $money->create($this->owner, $code, $name, $kind, $number);
        }

        $this->stepUp($this->owner);
        $staff = $full
            ? ['manager' => 'Mahbub Manager', 'accountant' => 'Asma Accountant', 'support' => 'Sumon Support', 'operator' => 'Opu Operator', 'collector' => 'Rubel Collector',
                'collector2' => 'Jewel Collector', 'technician' => 'Tareq Technician', 'network' => 'Nayeem Network', 'auditor' => 'Ayesha Auditor']
            : ['accountant' => 'Asma Accountant', 'support' => 'Sumon Support'];
        foreach ($staff as $login => $name) {
            $this->stepUp($this->owner);
            $this->users[$login] = (int) app(UserAdministration::class)->create($this->owner, $name, "{$login}@{$slug}.isp.test", rtrim($login, '2'), $this->password, sprintf('017110000%02d', count($this->users) + 1))['id'];
        }
        app(Messaging::class)->topUp($this->owner, 5000);
    }

    /** @param list<string> $habits used in turn */
    private function join(int $count, string $billing, array $habits, int $fee = 0): void
    {
        $customers = app(Customers::class);
        for ($i = 0; $i < $count; $i++) {
            $n = $this->serial++;
            $corporate = $billing === 'postpaid';
            $code = $corporate ? 'BIZ100' : ['HOME10', 'HOME20', 'HOME10', 'HOME40', 'HOME20'][$n % 5];
            $pop = $this->pops[$n % count($this->pops)];
            $phone = sprintf('01%d00%06d', [7, 8, 9, 6][$n % 4], 100 + $n);
            $name = $corporate ? ['Mirpur Diagnostic Centre', 'Pallabi Model School', 'Kazipara Traders Ltd.', 'Uttara Design Studio', 'Shewrapara Clinic'][$n % 5] : self::NAMES[$n % count(self::NAMES)];
            $zone = DB::connection('tenant')->table('pops')->where('id', $pop)->value('zone_id');
            $c = $customers->create($this->owner, [
                'name' => $name, 'phone' => $phone, 'address' => self::AREAS[$n % count(self::AREAS)], 'area' => Str::afterLast(self::AREAS[$n % count(self::AREAS)], ', '),
                'pop_id' => $pop, 'zone_id' => (int) $zone, 'branch_id' => (int) DB::connection('tenant')->table('zones')->where('id', $zone)->value('branch_id'),
                'customer_type' => $corporate ? 'corporate' : 'individual', 'nid_no' => $n % 3 === 0 ? '19900000'.sprintf('%05d', $n) : '',
            ]);
            $pppoe = $this->tenant->slug.sprintf('%03d', $n + 1);
            $conn = (int) $customers->addConnection($this->owner, $c['id'], $this->packages[$code], $pppoe, $this->password, $pop, $fee)['id'];
            DB::connection('tenant')->table('connections')->where('id', $conn)->update(['billing_type' => $billing]);
            $customers->setStatus($this->owner, $c['id'], 'active');
            app(CustomerExtras::class)->setConnectionStatus($this->owner, $c['id'], $conn, 'active');
            $router = $this->routerIds === [] ? null : $this->routerIds[$n % count($this->routerIds)];
            if ($router !== null) {
                $this->stepUp($this->owner);
                app(NetworkSync::class)->assignRouter($this->owner, $conn, $router);
            }
            $habit = $habits[$i % count($habits)];
            $this->people[] = ['id' => $c['id'], 'code' => $c['code'], 'conn' => $conn, 'conns' => [$conn], 'habit' => $habit,
                'pays' => $corporate ? 'bank' : ['counter', 'collector', 'bkash', 'counter', 'collector', 'bkash', 'nagad'][$n % 7],
                'type' => $billing, 'price' => (int) DB::connection('tenant')->table('packages')->where('id', $this->packages[$code])->value('price_minor'),
                'phone' => $phone, 'pppoe' => $pppoe, 'router' => $router];
        }
    }

    /** What happens every day: invoices go out and customers pay, each after their own habit. */
    private function billingDay(): void
    {
        $today = CarbonImmutable::instance($this->clock->now())->setTimezone('Asia/Dhaka')->startOfDay();
        $invoices = app(InvoiceService::class);
        $invoices->generateAll($today);
        $invoices->applyLateFees($today);
        $invoices->recognizeRevenue($today);

        $owed = DB::connection('tenant')->table('invoices')->whereNotIn('status', ['void', 'paid', 'written_off'])->orderBy('issue_date')->get()
            ->filter(fn ($i): bool => $invoices->outstanding($i) > 0)->groupBy('customer_id');
        foreach ($this->people as $p) {
            if ($p['type'] === 'recharge') {
                $this->rechargeIfDue($p, $today);

                continue;
            }
            $open = $owed->get($p['id']);
            if ($open === null) {
                continue;
            }
            $first = $open->first();
            $issued = CarbonImmutable::parse((string) $first->issue_date, 'Asia/Dhaka');
            $due = CarbonImmutable::parse((string) $first->due_date, 'Asia/Dhaka');
            $total = (int) $open->sum(fn ($i): int => $invoices->outstanding($i));
            $wait = 1 + $p['id'] % 4;
            $amount = match (true) {
                $p['habit'] === 'prompt' && $today->gte($issued->addDays($wait)) => $total,
                $p['habit'] === 'late' && $today->gte($due->addDays($wait + 3)) => $total,
                $p['habit'] === 'advance' && $today->gte($issued->addDays($wait)) => $total + 30_000,
                $p['habit'] === 'partial' && $today->gte($issued->addDays($wait)) && ! isset($this->paidPart[$first->id]) => intdiv($total * 6, 1000) * 100,
                // pays the first month and then no more; "new" has not paid yet
                $p['habit'] === 'defaulter' && $today->gte($issued->addDays($wait)) && DB::connection('tenant')->table('payments')->where('customer_id', $p['id'])->doesntExist() => $total,
                default => 0,
            };
            if ($amount > 0) {
                $this->paidPart[$first->id] = true;
                $this->pay($p, $amount);
            }
        }
    }

    /** @param array{id: int, code: string, conn: int, conns: list<int>, habit: string, pays: string, type: string, price: int, phone: string, pppoe: string, router: ?int} $p */
    private function rechargeIfDue(array $p, CarbonImmutable $today): void
    {
        $expires = DB::connection('tenant')->table('connections')->where('id', $p['conn'])->value('expires_on');
        $never = DB::connection('tenant')->table('payments')->where('customer_id', $p['id'])->doesntExist();
        // some let it lapse in the last five weeks
        if ($p['habit'] === 'defaulter' && ! $never && $today->gt($this->today->subDays(35))) {
            return;
        }
        if ($never || ($expires !== null && $today->gte(CarbonImmutable::parse((string) $expires, 'Asia/Dhaka')))) {
            $this->pay($p, $p['price'], $p['conn']);
        }
    }

    /** @param array{id: int, pays: string, phone: string} $p */
    private function pay(array $p, int $amount, ?int $connectionId = null): void
    {
        $payments = app(PaymentService::class);
        $accountant = $this->users['accountant'] ?? $this->owner;
        $key = 'demo-'.Str::uuid();
        $via = $p['pays'];

        if ($via === 'collector') {
            $app = app(CollectorApp::class);
            $mine = DB::connection('tenant')->table('collector_assignments')->where('customer_id', $p['id'])->value('collector_user_id');
            $m = $mine === null ? null : $app->membership((int) $mine);
            if ($m !== null && app(Collectors::class)->cashOnHand((int) $m->money_account_id) + $amount <= (int) $m->cash_limit_minor) {
                $app->receive($m, $p['id'], $amount, (string) Str::uuid());

                return;
            }
            $via = 'counter';
        }
        if ($via === 'counter') {
            if ($this->teller === 0) {
                $this->teller = app(TellerSessions::class)->open($accountant, $this->accounts['CASH1'], 0);
                $this->tellerCash = 0;
            }
            $payments->receive($accountant, $p['id'], $amount, 'cash', 'counter', $this->accounts['CASH1'], $key, targetConnectionId: $connectionId);
            $this->tellerCash += $amount;

            return;
        }
        $account = ['bkash' => 'BKASH1', 'nagad' => 'NAGAD1', 'bank' => 'BANK1'][$via];
        $payments->receive($accountant, $p['id'], $amount, $via, 'manual', $this->accounts[$account], $key,
            trxId: strtoupper(Str::random(10)), targetConnectionId: $connectionId, senderMsisdn: $via === 'bank' ? null : $p['phone']);
    }

    private function closeTeller(int $shortBy = 0): void
    {
        if ($this->teller !== 0) {
            app(TellerSessions::class)->close($this->users['accountant'] ?? $this->owner, $this->teller, max(0, $this->tellerCash - $shortBy), $shortBy > 0 ? 'Counted twice, still short' : null);
            $this->teller = 0;
        }
    }

    private function serviceDay(bool $sweeps): void
    {
        $this->closeTeller(CarbonImmutable::instance($this->clock->now())->isSameDay($this->today->subDays(9)) ? 5_000 : 0);
        $service = app(ServiceActions::class);
        $service->closeExpiredPromises();
        $service->resumePaused();
        app(PackageChanges::class)->applyScheduled();
        app(Messaging::class)->deliver(500);
        if ($sweeps) {
            $sweep = app(SuspensionSweep::class);
            foreach (['due', 'expiry'] as $kind) {
                $run = $sweep->run($kind);
                // a big batch waits for a person; older ones were approved, the last few days' are left to try
                if ($run['status'] === 'held_for_approval' && $run['run_id'] !== null && CarbonImmutable::instance($this->clock->now())->lt($this->today->subDays(3))) {
                    $this->stepUp($this->owner);
                    $sweep->approve($this->owner, $run['run_id']);
                }
            }
        }
        app(NetworkCommands::class)->runDue(500);
    }

    private function resellers(): void
    {
        $resellers = app(Resellers::class);
        $slug = $this->tenant->slug;
        $net = $resellers->create($this->owner, ['name' => 'Net Point (Kazipara)', 'phone' => '01700000701', 'email' => "netpoint@{$slug}.isp.test", 'address' => 'Kazipara bazar',
            'credit_limit_minor' => 500_000, 'low_balance_minor' => 200_000, 'can_create_customer' => true, 'can_suspend' => true]);
        $city = $resellers->create($this->owner, ['name' => 'City Cable Corner', 'phone' => '01700000702', 'address' => 'Pallabi', 'low_balance_minor' => 100_000]);
        foreach (['HOME10' => 38_000, 'HOME20' => 62_000, 'HOME40' => 95_000] as $code => $wholesale) {
            $resellers->setRate($this->owner, $net, $this->packages[$code], $wholesale);
            $resellers->setRate($this->owner, $city, $this->packages[$code], $wholesale + 2_000);
        }
        $this->stepUp($this->owner);
        $this->users['reseller'] = app(ResellerLogins::class)->add($this->owner, $net, 'Nasir (Net Point)', "reseller@{$slug}.isp.test", 'owner', $this->password, '01712000001')['id'];
        $this->stepUp($this->owner);
        app(ResellerLogins::class)->add($this->owner, $net, 'Net Point counter boy', "reseller.staff@{$slug}.isp.test", 'staff', $this->password, '01712000002');
        DB::connection('tenant')->table('users')->whereIn('email', ["reseller@{$slug}.isp.test", "reseller.staff@{$slug}.isp.test"])->update(['must_change_password' => false]);

        $wallet = app(ResellerWallet::class);
        $portal = app(ResellerPortal::class);
        $m = $portal->membership($this->users['reseller']) ?? throw new \RuntimeException('Reseller login missing.');
        $topup = $portal->requestTopup($m, '15000', 'bank', 'NP-OPEN-1', 'Opening balance');
        $this->stepUp($this->owner);
        $wallet->approveTopup($this->owner, $topup, $this->accounts['BANK1']);

        foreach (['Rina Akter', 'Jashim Uddin', 'Tuhin Ahmed', 'Sathi Begum', 'Biswajit Paul', 'Hasina Momtaz'] as $i => $name) {
            $c = $portal->createCustomer($m, ['name' => $name, 'phone' => '0170000060'.$i, 'address' => 'Kazipara', 'package_id' => $this->packages[$i % 2 === 0 ? 'HOME10' : 'HOME20'],
                'pppoe_username' => "{$slug}np".($i + 1), 'pppoe_password' => $this->password]);
            $conn = (int) $c['connection_id'];
            DB::connection('tenant')->table('connections')->where('id', $conn)->update(['status' => 'active', 'activated_at' => $this->clock->now()->format('Y-m-d H:i:s'), 'pop_id' => $this->pops[1]]);
            DB::connection('tenant')->table('customers')->where('code', $c['code'])->update(['status' => 'active']);
            $portal->recharge($m, $conn);
            if ($i < 4) {
                $this->resellerLines[] = $conn; // the other two let their line lapse
            }
        }
        $resellers->update($this->owner, $city, ['status' => 'suspended', 'note' => 'Stopped paying; waiting to settle.']);
    }

    private function renewResellerLines(CarbonImmutable $day): void
    {
        $portal = app(ResellerPortal::class);
        $m = $portal->membership($this->users['reseller']);
        $due = DB::connection('tenant')->table('connections')->whereIn('id', $this->resellerLines)->where('expires_on', '<=', $day->toDateString())->pluck('id');
        if ($m === null) {
            return;
        }
        foreach ($due as $conn) {
            $portal->recharge($m, (int) $conn);
        }
    }

    private function collectors(): void
    {
        $collectors = app(Collectors::class);
        foreach (['collector' => [3_000_000, 'Mirpur morning round'], 'collector2' => [1_500_000, 'Pallabi evening round']] as $login => [$limit, $route]) {
            $collectors->enrol($this->owner, $this->users[$login], $limit);
        }
        $codes = array_values(array_map(fn (array $p): string => $p['code'], array_filter($this->people, fn (array $p): bool => $p['pays'] === 'collector')));
        $half = (int) ceil(count($codes) / 2);
        $collectors->assign($this->owner, $this->users['collector'], array_slice($codes, 0, $half), 'Mirpur morning round');
        $collectors->assign($this->owner, $this->users['collector2'], array_slice($codes, $half), 'Pallabi evening round');
    }

    private function settleCollectors(): void
    {
        $app = app(CollectorApp::class);
        $collectors = app(Collectors::class);
        foreach (['collector', 'collector2'] as $login) {
            $m = $app->membership($this->users[$login]);
            if ($m === null || ($held = $collectors->cashOnHand((int) $m->money_account_id)) <= 0) {
                continue;
            }
            $id = $app->submitSettlement($m, (string) intdiv($held, 100), 'Weekly hand over');
            $this->stepUp($this->owner);
            $collectors->approveSettlement($this->owner, $id, $this->accounts['CASH1']);
        }
    }

    private function routers(): void
    {
        $routers = app(Routers::class);
        $sync = app(NetworkSync::class);
        $ids = [];
        foreach ([['m10-core', '10.200.1.2', $this->pops[0]], ['pallabi-edge', '10.200.1.3', $this->pops[2]]] as [$name, $host, $pop]) {
            $this->stepUp($this->owner);
            $ids[] = $routers->create($this->owner, ['name' => $name, 'host' => $host, 'pop_id' => $pop, 'api_user' => 'billing', 'api_password' => $this->password]);
        }
        foreach ($this->people as $i => $p) {
            $this->people[$i]['router'] = $ids[$i % 2];
            $this->stepUp($this->owner);
            $sync->assignRouter($this->owner, $p['conn'], $ids[$i % 2]);
        }
        foreach ($ids as $id) {
            $this->stepUp($this->owner);
            $sync->syncProfiles($this->owner, $id);
            $sync->syncSecrets($this->owner, $id);
        }
    }

    private function scenarios(): void
    {
        $db = DB::connection('tenant');
        $o = $this->owner;
        $today = $this->today;
        $service = app(ServiceActions::class);
        $invoices = app(InvoiceService::class);
        $payments = app(PaymentService::class);

        // targets, discounts, a price rise next month
        $targets = app(TargetsAndDiscounts::class);
        foreach ($db->table('branches')->pluck('id') as $branch) {
            $targets->setTarget($o, $today->format('Y-m'), (int) $branch, 'new_customers', 20);
            $targets->setTarget($o, $today->format('Y-m'), (int) $branch, 'collection_minor', 6_000_000);
        }
        $targets->createPlan($o, 'ANNUAL', 'One year in advance', 'percent', 10, 12, true);
        $targets->createPlan($o, 'REFER', 'Brought a neighbour', 'fixed', 10_000, 1, false);
        $this->stepUp($o);
        app(Discounts::class)->grant($o, $this->people[1]['id'], 'percent', 1000, $today->toDateString(), null, 'Long-time customer');
        app(Packages::class)->changePrice($o, $this->packages['HOME20'], 85_000, $today->addMonthNoOverflow()->startOfMonth()->toDateString());

        // invoices: a one-off sale, a void, a credit note, a write-off
        $this->stepUp($o);
        $invoices->issueManual($o, $this->people[0]['id'], 'Wi-Fi router (TP-Link C6)', 320_000);
        $this->stepUp($o);
        $wrong = $invoices->issueManual($o, $this->people[2]['id'], 'Fiber shifting charge', 50_000);
        $this->stepUp($o);
        $invoices->void($o, $wrong, 'Raised for the wrong customer');
        $this->stepUp($o);
        $disputed = $invoices->issueManual($o, $this->people[4]['id'], 'Extra fiber (40 m)', 80_000);
        $this->stepUp($o);
        $invoices->creditNote($o, $disputed, 20_000, 'Only 30 m was used');
        $gone = collect($this->people)->firstWhere('habit', 'defaulter');
        $bad = $db->table('invoices')->where('customer_id', $gone['id'])->whereNotIn('status', ['void', 'paid'])->orderBy('issue_date')->first();
        if ($bad !== null) {
            $this->stepUp($o);
            $invoices->writeOff($o, (int) $bad->id, 'Customer has left the area');
        }

        // payments: one big bank payment, a reversal, a refund done, one waiting and one refused
        $accountant = $this->users['accountant'];
        $big = $payments->receive($accountant, $this->people[34]['id'], 900_000, 'bank', 'manual', $this->accounts['BANK1'], 'demo-big', trxId: 'CHQ-558812', notes: 'Two months in advance')['payment_id'];
        $bounced = $payments->receive($accountant, $this->people[6]['id'], 50_000, 'bkash', 'manual', $this->accounts['BKASH1'], 'demo-bounced', trxId: 'BKX0BOUNCE1')['payment_id'];
        $this->stepUp($o);
        $payments->reverse($o, $bounced, 'The bKash transaction was cancelled');
        $extra = $payments->receive($accountant, $this->people[8]['id'], 120_000, 'nagad', 'manual', $this->accounts['NAGAD1'], 'demo-extra', trxId: 'NGD0EXTRA01')['payment_id'];
        $this->stepUp($accountant);
        $payments->refund($accountant, $extra, 50_000, 'Paid twice by mistake', $this->accounts['NAGAD1']);
        $desk = app(ApprovalDesk::class);
        $this->login($accountant);
        $desk->refund($accountant, $big, 450_000, 'Wants one month back', $this->accounts['BANK1']);

        // service: promises (given, waiting, refused), exemption, block, pause, package changes
        $support = $this->users['support'];
        $late = $db->table('connections')->where('status', 'active')->where('service_level', '!=', 'full')->where('billing_type', 'prepaid_invoice')->orderBy('id')->pluck('id')->all();
        $good = array_values(array_map(fn (array $p): int => $p['conn'], array_filter($this->people, fn (array $p): bool => $p['habit'] === 'prompt' && $p['type'] === 'prepaid_invoice')));
        $late = array_values(array_unique(array_merge(array_map('intval', $late), $good)));
        $this->login($support);
        $service->promise($support, $late[0], $today->addDays(2)->toDateString(), 'Will pay after salary');
        $desk->promise($support, $late[1], $today->addDays(6)->toDateString(), 'Shop owner is out of town until Sunday');
        $desk->promise($support, $late[2], $today->addDays(5)->toDateString(), 'Asked for a few more days');
        $refused = $db->table('approval_requests')->where('subject_id', $late[2])->where('status', 'pending')->value('id');
        if ($refused !== null) {
            app(ApprovalService::class)->reject($o, (string) $refused, 'Has not paid for two months');
        }
        $this->stepUp($o);
        $service->exempt($o, $good[3], 'Mosque connection', $today->addMonths(6)->toDateString());
        $this->stepUp($o);
        $service->block($o, $good[4], 'Reselling to neighbours');
        $this->stepUp($o);
        $service->pause($o, $good[5], $today->addDays(20)->toDateString(), 'Family is away for the holidays');
        $this->stepUp($o);
        app(PackageChanges::class)->change($o, $good[6], $this->packages['HOME40'], 'next_cycle');
        $this->stepUp($o);
        app(PackageChanges::class)->change($o, $good[7], $this->packages['HOME40'], 'immediate');

        // outages
        ($this->setNow)($today->subDays(4)->setTime(15, 0));
        $old = $service->openOutage($o, 'Fiber cut near Kazipara', $this->pops[1]);
        ($this->setNow)($today->subDays(4)->setTime(18, 30));
        $service->closeOutage($o, $old);
        $this->at($today);
        $service->openOutage($o, 'Power failure at Sector 7', $this->pops[3]);

        // a reseller top-up waiting for approval
        $portal = app(ResellerPortal::class);
        if (($m = $portal->membership($this->users['reseller'])) !== null) {
            $portal->requestTopup($m, '5000', 'bkash', 'NPTOPUP9X2', 'For next month');
        }

        // someone who left, someone signed up but not connected yet, someone barred
        $extras = app(CustomerExtras::class);
        $customers = app(Customers::class);
        $this->stepUp($o);
        $extras->setConnectionStatus($o, $gone['id'], $gone['conn'], 'terminated');
        $customers->setStatus($o, $gone['id'], 'left', 'Moved to another city');
        $new = $customers->create($o, ['name' => 'Shuvo Ahmed', 'phone' => '01700000777', 'address' => 'Block E, Pallabi']);
        $customers->addConnection($o, $new['id'], $this->packages['HOME20'], $this->tenant->slug.'new1', $this->password, $this->pops[2], 150_000);
        $barred = $customers->create($o, ['name' => 'Kuddus Ali', 'phone' => '01700000778', 'address' => 'Senpara']);
        $customers->setStatus($o, $barred['id'], 'blocked', 'Old dues from a previous address');

        $this->support();
        $this->incoming();
        $this->extras($good);
        $this->network();

        // a collector's cash: one hand-over waiting for a decision
        $app = app(CollectorApp::class);
        $m = $app->membership($this->users['collector']);
        if ($m !== null) {
            $mine = $db->table('collector_assignments')->where('collector_user_id', $this->users['collector'])->value('customer_id');
            if ($mine !== null) {
                $app->receive($m, (int) $mine, 50_000, (string) Str::uuid(), note: 'Advance for next month');
                $app->submitSettlement($m, '500', 'Rest tomorrow');
            }
        }
        app(Devices::class)->request($this->users['collector2'], 'Jewel\'s Redmi 12', 'Mozilla/5.0 (Linux; Android 14)');

        // today's counter is still open
        $this->teller = app(TellerSessions::class)->open($accountant, $this->accounts['CASH1'], 100_000);
        app(Messaging::class)->deliver(500);
        app(NetworkCommands::class)->runDue(500);
        // there is no real router: without credentials the scheduler leaves their last known state alone
        $db->table('routers')->update(['api_user_encrypted' => null, 'api_password_encrypted' => null]);
    }

    private function support(): void
    {
        $tickets = app(Tickets::class);
        $tech = $this->users['technician'];
        $this->ticket(0, 'No internet since morning', 'no_internet', 'high', $tech);
        $slow = $this->ticket(1, 'Speed is very slow at night', 'slow', 'normal', $tech);
        $tickets->comment($this->owner, $slow, 'Signal is -27 dBm, the patch cord needs changing.');
        $this->ticket(2, 'Bill shows more than my package', 'billing', 'normal', $this->users['accountant']);
        $this->ticket(5, 'Want to shift the line to the 4th floor', 'other', 'low', null);
        $this->ticket(7, 'রাউটারের লাল বাতি জ্বলছে', 'no_internet', 'high', null);
        $done = $this->ticket(10, 'Forgot Wi-Fi password', 'general', 'low', $tech);
        $tickets->comment($this->owner, $done, 'Reset over the phone.');
        $tickets->close($this->owner, $done);
    }

    private function ticket(int $person, string $subject, string $category, string $priority, ?int $assignee): int
    {
        $tickets = app(Tickets::class);
        $id = $tickets->create($this->owner, $this->people[$person]['id'], $subject, null, $category, $priority, $this->people[$person]['conn']);
        if ($assignee !== null) {
            $tickets->assign($this->owner, $id, $assignee);
        }

        return $id;
    }

    /** Money messages forwarded from the office phone: one matches by itself, others wait for a person. */
    private function incoming(): void
    {
        $incoming = app(IncomingPayments::class);
        $this->stepUp($this->owner);
        $device = $incoming->registerDevice($this->owner, 'Office bKash phone', $this->accounts['BKASH1']);
        $row = $incoming->deviceFor($device['token']);
        if ($row === null) {
            return;
        }
        $known = $this->people[2]['phone'];
        app(CustomerExtras::class)->addPaymentNumber($this->owner, $this->people[2]['id'], 'bkash', $known, 'Own number');
        foreach ([[$known, '500.00', 'DEMOSMS001'], ['01700999111', '800.00', 'DEMOSMS002'], ['01700999222', '1,250.00', 'DEMOSMS003'], ['01700999333', '60.00', 'DEMOSMS004']] as [$from, $taka, $trx]) {
            $incoming->ingestSms($row, 'bKash', "You have received Tk {$taka} from {$from}. Fee Tk 0.00. Balance Tk 45,000.00. TrxID {$trx} at ".$this->today->format('d/m/Y').' 09:15');
        }
    }

    /** @param list<int> $good */
    private function extras(array $good): void
    {
        $extras = app(CustomerExtras::class);
        $o = $this->owner;
        $extras->setTags($o, $this->people[0]['id'], ['VIP', 'fiber']);
        $extras->setTags($o, $this->people[34]['id'], ['corporate', 'monthly-invoice']);
        $extras->addPaymentNumber($o, $this->people[0]['id'], 'nagad', '01700000555', 'Spouse');

        $png = tempnam(sys_get_temp_dir(), 'demo');
        file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
        $front = $extras->uploadDocument($o, $this->people[0]['id'], 'nid_front', new UploadedFile($png, 'nid-front.png', 'image/png', null, true));
        $extras->uploadDocument($o, $this->people[0]['id'], 'photo', new UploadedFile($png, 'photo.png', 'image/png', null, true));
        $extras->approveDocument($o, $this->people[0]['id'], $front);
        @unlink($png);

        // an import that is waiting for its columns to be matched
        $csv = tempnam(sys_get_temp_dir(), 'demo');
        file_put_contents($csv, "Client Name,Mobile,User ID,Package,Monthly Bill,Due,Status\nSelim Mia,01700000551,old001,10Mbps,500,0,Active\nRuna Laila,01700000552,old002,20Mbps,800,800,Active\nBad Row,12345,old003,20Mbps,800,0,Active\n");
        $this->stepUp($o);
        app(ImportService::class)->upload($o, $csv, 'old-software-export.csv');
        @unlink($csv);
    }

    private function network(): void
    {
        $db = DB::connection('tenant');
        $driver = app(NetworkDriver::class);
        $routers = $db->table('routers')->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
        if (! $driver instanceof FakeDriver || $routers === []) {
            return;
        }
        foreach ($routers as $i => $routerId) {
            $lines = $db->table('connections')->join('packages', 'packages.id', '=', 'connections.package_id')->where('router_id', $routerId)
                ->whereIn('connections.status', ['active', 'paused'])->orderBy('connections.id')->get(['connections.pppoe_username', 'connections.service_level', 'packages.code']);
            $driver->secrets[$routerId] = [];
            foreach ($lines->slice(1) as $l) {
                $driver->secrets[$routerId][$l->pppoe_username] = ['name' => (string) $l->pppoe_username, 'profile' => NetworkSync::profileName((string) $l->code), 'disabled' => $l->service_level === 'disabled', 'password' => $this->password];
            }
            // someone added a user by hand on the router: reconciliation should report it
            $driver->secrets[$routerId]['handmade'.($i + 1)] = ['name' => 'handmade'.($i + 1), 'profile' => 'default', 'disabled' => false, 'password' => 'x'];
            $names = $db->table('connections')->where('router_id', $routerId)->where('status', 'active')->where('service_level', 'full')->limit(18)->pluck('pppoe_username');
            $driver->sessions = [];
            foreach ($names as $n => $name) {
                $driver->sessions[] = ['session_id' => "{$routerId}-{$n}", 'username' => (string) $name, 'ip' => "100.64.{$routerId}.".($n + 10), 'mac' => sprintf('AA:BB:CC:%02X:%02X:%02X', $routerId, $n, 1), 'uptime_sec' => mt_rand(600, 200_000)];
            }
            app(SessionMonitor::class)->poll($routerId);
            app(Reconciler::class)->run($routerId);
            $this->stepUp($this->owner);
            app(IpLog::class)->addMapping($this->owner, $routerId, "100.64.{$routerId}.0/24", '103.0.0.'.(10 + $i), 1024, 65535, $this->today->subMonths(2)->toDateString());
        }
    }

    private function stepUp(int $userId): void
    {
        app(StepUp::class)->grant($userId);
    }

    /** Some services record who asked from the signed-in user. */
    private function login(int $userId): void
    {
        auth()->guard('web')->setUser(TenantUser::query()->findOrFail($userId));
    }
}
