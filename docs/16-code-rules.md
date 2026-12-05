# কোড নিয়ম (Code Rules)

সম্পর্কিত: [CLAUDE.md](../CLAUDE.md) (সংক্ষেপ), [03-architecture.md](03-architecture.md), [ADR-0001](adr/0001-admin-ui-inertia-vue.md), [ADR-0002](adr/0002-own-tenancy-layer.md), [ADR-0003](adr/0003-dev-environment.md), [ADR-0004](adr/0004-ui-kit-and-theme.md), roadmap §৫ (Definition of Done)

> এই নিয়মগুলো মানুষ ও AI এজেন্ট দুজনের জন্যই। যেগুলো টুল দিয়ে ধরা যায় (Pint, PHPStan, Pest arch test, ESLint), সেগুলো CI-তে বাধ্যতামূলক; বাকিগুলো code review-তে। নিয়ম ভাঙতে হলে PR-এ কারণ লিখুন, আর স্থায়ী ব্যতিক্রম হলে এই ডকে যোগ করুন।

## ০. মূল নীতি
1. **কোড ইংরেজিতে:** ক্লাস, মেথড, ভেরিয়েবল, কমেন্ট, commit message ইংরেজি। ব্যবহারকারী যা দেখে তার সব টেক্সট lang ফাইলে (`lang/bn`, `lang/en`), কখনো কোডে বা template-এ সরাসরি নয়।
2. **ব্যবসায়িক যুক্তি শুধু Service-এ।** Controller, Job, Listener, Command, Vue component পাতলা।
3. **টাকা কখনো float নয়,** সময় কখনো timezone ছাড়া নয়, tenant কখনো context ছাড়া নয়।
4. **ব্যবসায়িক নিয়ম hardcode নয়:** `SettingsResolver`/policy DTO দিয়ে (09 ডক)।
5. **বাহ্যিক side effect** (রাউটার, SMS, gateway, HTTP) কখনো DB transaction-এর ভেতরে নয়; commit-এর পরে queue/outbox দিয়ে।

## ১. ফোল্ডার গঠন (modular monolith)
```
app/
  Domain/
    Tenancy/  Platform/  Access/  Settings/  Ledger/
    Customers/  Billing/  Payments/  Network/  Service/
    Resellers/  Collections/  Sms/  Support/  Migration/  Reports/
  Http/
    Controllers/Admin/      Inertia page controller
    Controllers/Api/V1/     JSON API (14 ডক)
    Controllers/Central/    platform admin
    Controllers/Hooks/      gateway/SMS ingest
    Requests/  Resources/  Middleware/
  Support/                  framework-স্তরের সাহায্যকারী (domain যুক্তি নয়)
database/migrations/central/
database/migrations/tenant/
resources/js/               (ADR-0004; starter kit-এর গঠন)
  pages/  layouts/  components/ui/  components/app/  composables/  lib/  types/
lang/bn/  lang/en/
tests/Unit/  Feature/  Isolation/  Arch/  Property/
```
প্রতিটি domain মডিউলের ভেতরে (যা লাগে শুধু সেটুকু):
```
Models/  Services/  Repositories/  Data/ (DTO)  Enums/  Events/  Listeners/
Jobs/  Policies/  Exceptions/  Contracts/ (interface)
```
**মডিউল-সীমা:**
- অন্য মডিউলের টেবিলে **লেখা** শুধু সেই মডিউলের Service দিয়ে। পড়ার জন্য Eloquent relation চলবে।
- `Ledger` মডিউলে লেখে শুধু `LedgerService`, আর সেটা ডাকে শুধু অন্য মডিউলের Service, তাদের মূল transaction-এর ভেতরে। Listener/Job থেকে নয় (arch test)।
- `Network` মডিউলের বাইরে কেউ MikroTik ক্লায়েন্ট ছোঁয় না; সবাই `NetworkDriver` কমান্ড দেয়।
- `Tenancy` মডিউলের বাইরে কেউ `central` connection বা সরাসরি `Redis::` ব্যবহার করে না (ADR-0002)।

## ২. PHP ও Laravel
### ২.১ ভাষা-স্তর
- প্রতিটি ফাইলে `declare(strict_types=1);` (Pint)।
- Service, DTO, Action, Job, Listener, Policy, Exception: `final`। Model-এ বাধ্যতামূলক নয়।
- সব parameter, return ও property-তে type। `mixed` শুধু কারণসহ। Collection/array-এর জন্য PHPDoc generic (`array<int, Invoice>`, `Collection<int, Payment>`)।
- স্ট্যাটাস ও ধরন: string-backed `enum` (DB-তে varchar; 08 ডক §০)। Magic string নয়।
- `match` ব্যবহার করুন, `switch` নয়। নাম-ভিত্তিক argument যেখানে অর্থ স্পষ্ট করে।
- Strict তুলনা (`===`), `empty()` নয়।

### ২.২ Controller → Service → Repository
```php
final class PaymentController
{
    public function store(StorePaymentRequest $request, PaymentService $payments): RedirectResponse
    {
        $payment = $payments->record($request->toData());

        return to_route('payments.show', $payment->uuid)->with('success', __('payments.recorded'));
    }
}
```
- **Controller:** validate (FormRequest) → DTO → একটি Service কল → Resource/Inertia/redirect। প্রতি action-এ মোটামুটি ১০ লাইনের বেশি নয়। Controller-এ query, transaction বা ব্যবসায়িক শর্ত নয়।
- **FormRequest:** validation আর `authorize()` (Policy ডাকে)। `toData()` দিয়ে readonly DTO ফেরায়।
- **DTO:** `final readonly class`, শুধু typed property। Service কখনো `Request` বা কাঁচা `array` নেয় না।
- **Service:** ব্যবসায়িক যুক্তি ও transaction-সীমা। যে public মেথড লেখে, সে নিজের `DB::transaction()` খোলে; ledger পোস্টিং তার ভেতরেই। একটি Service অন্যটিকে ডাকতে পারে (একই transaction-এ যোগ হয়)।
- **Repository:** query এখানে (filter, search, report, lock)। Service-এ query builder chain নয়। Interface শুধু যেখানে বদলানোর কথা আছে (usage ডেটা MySQL → ClickHouse, `NetworkDriver`)।
- **Inertia ও API controller** দুটোই একই Service ডাকে (ADR-0001)।

### ২.৩ টাকা
- শুধু `Money` value object (ভেতরে পূর্ণসংখ্যা পয়সা)। কলাম `*_minor` BIGINT।
- গুণ-ভাগ শুধু `Money::mulDivRound()` দিয়ে (proration, শতাংশ, basis point); রাউন্ডিং নিয়ম 10 ডক অনুযায়ী।
- `float`, `round()`, `number_format()` আর্থিক মডিউলে নিষিদ্ধ (`Billing`, `Payments`, `Ledger`, `Resellers`, `Collections`; PHPStan rule/arch test)।
- টাকার ফরম্যাট সার্ভারে নয় (রসিদ/PDF বাদে); API ও page prop-এ `amount_minor` পূর্ণসংখ্যা।

### ২.৪ সময়
- `CarbonImmutable` সবখানে (`Date::use(CarbonImmutable::class)`)।
- Domain কোডে `now()`/`today()` নয়; ইনজেক্ট করা `Clock` (PSR-20) ব্যবহার করুন, যাতে টেস্টে সময় ঠিক করা যায়।
- DB-তে `DATETIME` UTC। ব্যবসায়িক তারিখ (due date, period) `DATE`, tenant timezone (`Asia/Dhaka`) অনুযায়ী `BusinessCalendar` দিয়ে।

### ২.৫ Eloquent ও DB
- non-production-এ `Model::shouldBeStrict()` (lazy loading, অজানা attribute, চুপচাপ বাদ পড়া attribute ধরা)।
- `$fillable` স্পষ্ট; `$guarded = []` নয়; `$request->all()` সরাসরি model-এ নয়।
- কাঁচা SQL-এ সবসময় binding; ব্যবহারকারীর ইনপুট কখনো `DB::raw`-এ নয়।
- বাইরে দেখানো ID সবসময় `uuid` (ULID); route model binding `uuid` দিয়ে (14 ডক §২.১)।
- আর্থিক টেবিলে update/delete নয়; সংশোধন reversal দিয়ে (08 ডক)।
- লক: `lockForUpdate()` শুধু Repository-তে, স্পষ্ট নামের মেথডে (`findForAllocation()`)।

### ২.৬ Event, Job, Listener
- Event নাম অতীত কালে (`PaymentReceived`, `ConnectionSuspended`); payload-এ ID আর schema version; outbox-এ লেখা হয় মূল transaction-এর ভেতরে (14 ডক)।
- Listener ও Job **idempotent**: `processed_events` বা run-key দিয়ে দ্বিতীয়বার চললে কিছু বদলায় না।
- Listener কখনো journal লেখে না (arch test)।
- Job-এ model নয়, ID বা DTO পাঠান; `$tries`, `$backoff`, `$timeout` স্পষ্ট; `TenantConcurrencyLimit` middleware (ADR-0002)।
- রাউটারে কাজ শুধু `NetworkCommand` → queue → `NetworkDriver` (03 ডক)।

### ২.৭ Exception ও error
- নিজস্ব exception `DomainException` (আমাদের base) থেকে, প্রতিটির একটি স্থির error code, যা API-তে RFC 7807-এর `type` হয় (14 ডক)।
- সাধারণ `\Exception` throw নয়; exception গিলে ফেলা নয় (অন্তত log ও metric)।
- ব্যবহারকারীর বার্তা lang key দিয়ে; ভেতরের বিবরণ (SQL, stack) কখনো ব্যবহারকারীকে নয়।

### ২.৮ কনফিগ ও secret
- `env()` শুধু `config/*.php`-এ। ব্যবসায়িক নিয়ম `config()`-এ নয়, `SettingsResolver`-এ।
- Secret (router, gateway, SMS key, NID) encrypted cast-এ (tenant data key; ADR-0002 #১২)।
- লগ, exception বার্তা, page prop ও API response-এ secret, পূর্ণ NID বা পাসওয়ার্ড কখনো নয়। ফোন নম্বর রোল অনুযায়ী মাস্ক (`ui.mask_phone_for_roles`)।

### ২.৯ নামকরণ
| জিনিস | নিয়ম | উদাহরণ |
|---|---|---|
| ক্লাস | PascalCase, ভূমিকা-প্রত্যয় | `InvoiceService`, `StorePaymentRequest`, `CustomerResource` |
| মেথড, ভেরিয়েবল | camelCase, ক্রিয়াপদ দিয়ে মেথড | `recordPayment()`, `$amountMinor` |
| টেবিল, কলাম | snake_case, টেবিল বহুবচন | `payment_tax_deductions`, `due_date` |
| Route নাম | dot, resource অনুযায়ী | `customers.show`, `payments.store` |
| URL | kebab-case | `/tax-deductions` |
| Permission | dot.case (13 ডক) | `payments.tax_deduction.record` |
| Setting key | dot.snake (09 ডক) | `suspend.grace_days` |
| Lang key | `module.screen.item` | `customers.list.title` |
| Vue component | PascalCase ফাইল | `CustomerStatusBadge.vue` |
| Composable | `use` + নাম | `useMoney()`, `useTenantSettings()` |

## ৩. Migration ও DB schema
- Central আর tenant migration আলাদা ফোল্ডারে; tenant migration batched runner দিয়ে চলে (ADR-0002 #১০)।
- Merge হওয়া migration কখনো বদলানো হয় না; নতুন migration লিখুন।
- Backward-compatible: expand → migrate → contract (roadmap §৫)। কলাম মোছা আলাদা রিলিজে, কোড আর না পড়লে।
- টাকা `BIGINT` `*_minor`, সময় `DATETIME` UTC, enum `VARCHAR`, idempotency কলামে UNIQUE (08 ডক §০)।
- Production-এ rollback নয়, forward-fix। `down()` লিখুন লোকাল/CI-র জন্য।
- Setting definition আর permission catalog কোডের এক উৎস থেকে seed হয়; হাতে DB-তে নয়।

## ৪. HTTP, API ও Inertia
- API নিয়ম 14 ডক অনুযায়ী: RFC 7807 error, `Idempotency-Key`, cursor pagination, ULID।
- প্রতিটি action-এ Policy (scope ও limit সহ, 13 ডক)। UI-তে বোতাম লুকানো নিরাপত্তা নয়।
- টাকা-প্রবেশের ফর্ম (পেমেন্ট, রিচার্জ) প্রতি ফর্ম-ইনস্ট্যান্সে একটি idempotency key পাঠায়, যাতে দুবার ক্লিকে দুবার পেমেন্ট না হয়।
- Inertia page prop: শুধু API Resource দিয়ে, স্পষ্ট allowlist; বড় তালিকা lazy/deferred prop। Shared prop: ব্যবহারকারী, permission তালিকা, tenant branding, locale ও `ui.*` setting, flash।
- Upload: mime ও আকার যাচাই, tenant disk-এ, signed temporary URL (ADR-0002 #৭)।

## ৫. Frontend (Vue 3 + TypeScript)
- `<script setup lang="ts">`, শুধু Composition API। Options API নয়।
- TypeScript `strict`; `any` নিষিদ্ধ (ESLint error)। Page prop-এর টাইপ PHP DTO/Resource/enum থেকে জেনারেট (যেমন `spatie/laravel-typescript-transformer`), হাতে লেখা নয়।
- Route URL হাতে লেখা নয়; starter kit-এর typed route helper দিয়ে।
- `components/ui/` = shadcn-vue থেকে আসা মৌলিক component; page-নির্দিষ্ট প্রয়োজনে এগুলো বদলাবেন না, `components/app/`-এ মুড়িয়ে নিন। থিম-স্তরের বদল (টোকেন, density) `ui/`-তে চলবে।
- আমাদের নিজস্ব component (`components/app/`) 05 ডক §৩.৮-এর তালিকা অনুযায়ী (`AppDataTable`, `MoneyText`, `MoneyInput`, `StatusBadge`, `PaymentDialog`, `CommandPalette` ইত্যাদি)। একই কাজের জন্য দ্বিতীয় component নয়।
- প্রতিটি নতুন স্ক্রিন 05 ডক §৩.৯-এর ব্যবহার-বান্ধবতার নিয়ম মেনে; PR-এর স্ক্রিনশটে light ও dark দুটোই।
- **রঙ শুধু টোকেন দিয়ে** (`bg-primary`, `text-success`, `border-border`); `bg-[#...]` বা স্ট্যাটাসের জন্য সরাসরি `text-red-600` নয় (ADR-0004)।
- Template-এ টেক্সট নয়, `t('...')`। বাংলা ও ইংরেজি দুটো key-ই থাকতে হবে (CI-তে parity চেক)।
- সব মাপ (font, spacing) `rem`-এ, `px` নয় (border ও shadow বাদে), যাতে `ui.font_scale` পুরো অ্যাপে কাজ করে।
- টাকার ইনপুট শুধু `MoneyInput` দিয়ে: বাংলা ও ইংরেজি দুই অঙ্কই নেয়, string থেকে সরাসরি পয়সায় রূপান্তর করে (float দিয়ে নয়)।
- টাকা `MoneyText`/`formatMoney()` দিয়ে: লাখ-কোটি grouping (১২,৩৪,৫৬৭), `ui.numerals` অনুযায়ী বাংলা বা ইংরেজি অঙ্ক, `ui.currency_symbol_position`। তারিখ `DateText` দিয়ে, `ui.date_format` আর tenant timezone।
- State: page data Inertia prop থেকে; component-এর নিজস্ব state `ref`/composable-এ। Pinia শুধু যদি page পেরিয়ে client state লাগে (যেমন collector-এর অফলাইন কিউ)।
- Form: Inertia `useForm`, সার্ভারের validation error ক্ষেত্রের পাশে, চলাকালীন submit বন্ধ।
- ভারী লাইব্রেরি নয় (moment, পুরো lodash)। তারিখে `Intl`/`@internationalized/date`; chart লাইব্রেরি শুধু যে page-এ লাগে সেখানে lazy load।
- Accessibility: প্রতিটি input-এর label, দৃশ্যমান focus, কীবোর্ডে টেবিল ও dialog চলে, মোবাইলে tap target ≥ ৪৪px (05 ডক §৭)।

## ৬. টেস্ট
- Pest। টেস্টের নাম আচরণ বর্ণনা করে (`it('allocates payment to the oldest unpaid invoice first')`)।
- স্যুট: `Unit`, `Feature`, `Isolation` (ADR-0002), `Arch` (মডিউল-সীমা ও নিষেধ), `Property` (আর্থিক, suspension, payment; লাইব্রেরি scaffold-এ ঠিক হবে)।
- প্রতিটি Service-এর লেখার মেথডে টেস্ট; প্রতিটি setting মানের প্রভাবে টেস্ট (roadmap §৫)।
- বাহ্যিক কিছুতে আসল কল নয়: `Http::preventStrayRequests()`, `FakeDriver`, `FakeGateway`, `FakeSmsDevice`।
- সময়-নির্ভর টেস্টে `Clock` ঠিক করা; `sleep` নয়।
- Frontend: `lib/`-এর ফরম্যাটিং ফাংশনে (টাকা, তারিখ, বাংলা অঙ্ক) Vitest টেস্ট বাধ্যতামূলক। গুরুত্বপূর্ণ ফ্লোর (পেমেন্ট নেওয়া, suspend/reactivate) end-to-end টেস্ট P4 থেকে।
- Bug ঠিক করলে আগে ব্যর্থ টেস্ট, তারপর fix।

## ৭. টুল ও CI গেট
| টুল | কাজ | নিয়ম |
|---|---|---|
| Pint | PHP ফরম্যাট | preset `laravel` + `declare_strict_types`, `strict_comparison`, `ordered_imports` |
| Larastan (PHPStan) | static analysis | level 8 থেকে শুরু (নতুন প্রকল্প, পরে বাড়ানো কঠিন), P4-এর মধ্যে `max` |
| Pest | টেস্ট | সব স্যুট; Isolation ও Arch লাল হলে merge নয় |
| ESLint + Prettier | JS/TS/Vue | flat config, `vue` + `typescript-eslint`, `prettier-plugin-tailwindcss` (class ক্রম) |
| `vue-tsc` | টাইপ চেক | error শূন্য |
| `composer audit`, `npm audit` | নির্ভরতা নিরাপত্তা | High/Critical হলে CI লাল |
| License চেক | শুধু ফ্রি ও permissive license (§১০) | allowlist-এর বাইরে হলে CI লাল |
| Lang parity | bn/en key মিল | অনুপস্থিত key হলে CI লাল |
| OpenAPI diff, event schema | চুক্তি | ভাঙা পরিবর্তন হলে CI লাল (roadmap §৬) |

**`.editorconfig`:** UTF-8, LF, শেষে newline; PHP ৪ space; JS/TS/Vue/JSON/YAML/CSS ২ space।
**`.gitattributes`:** `* text=auto eol=lf` (Windows-এ CRLF সমস্যা এড়াতে; ADR-0003)।

## ৮. Git ও Pull Request
- Trunk-based, ছোট শাখা: `feat/…`, `fix/…`, `chore/…`, `docs/…`।
- Commit: Conventional Commits, scope = মডিউল (`feat(billing): add proration preview`)।
- PR ছোট রাখুন (মোটামুটি ৪০০ লাইনের কম diff); অসমাপ্ত কাজ feature flag-এর পেছনে।
- PR বিবরণে: কী ও কেন, টেস্ট, ডক হালনাগাদ হয়েছে কি, migration নিরাপদ কি, UI হলে স্ক্রিনশট (bn ও en, light ও dark)।
- `Billing`, `Payments`, `Ledger`, `Service` (suspension), `Access`, `Tenancy` মডিউলের কোডে দুই-জন রিভিউ (roadmap §৬)।
- CI লাল থাকলে merge নয়। আর্থিক পরিবর্তনের রিলিজ শুক্রবার বা মাসের শুরুতে নয়।
- ডিজাইন ডকের নিয়ম বদলালে একই PR-এ ডক হালনাগাদ।

## ৯. নিরাপত্তা চেকলিস্ট (প্রতি PR)
- [ ] নতুন নির্ভরতা থাকলে তার license §১০-এর allowlist-এ আছে
- [ ] নতুন action-এ Policy ও scope আছে
- [ ] tenant context ছাড়া কোনো query/job/cache/file নেই
- [ ] secret বা সংবেদনশীল ডেটা লগ, prop বা response-এ যাচ্ছে না
- [ ] ব্যবহারকারীর ইনপুট validate হয়েছে, কাঁচা SQL-এ binding
- [ ] টাকা-প্রবেশের পথ idempotent
- [ ] রাউটার/SMS/gateway-এর কাজ transaction-এর বাইরে, shadow mode গার্ড মানছে

## ১০. নির্ভরতা ও license (শুধু ফ্রি)
মালিকের সিদ্ধান্ত (২০২৬-১২-০৫): **কোনো পেইড template, UI kit, component বা লাইব্রেরি নয়।** সব নির্ভরতা ফ্রি ও ওপেন-সোর্স (ADR-0004)।

| অনুমোদিত (allowlist) | শুধু আইনি পর্যালোচনার পর | নিষিদ্ধ |
|---|---|---|
| MIT, BSD-2/3-Clause, Apache-2.0, ISC; ফন্টে SIL OFL | LGPL, MPL, GPL (সার্ভার-সাইড) | যেকোনো পেইড/commercial license, "personal বা non-commercial use only", AGPL ও SSPL (SaaS-এ পুরো সোর্স প্রকাশের দায়), license নেই এমন কোড |

- নতুন composer বা npm প্যাকেজ যোগ করলে PR-এ তার নাম, কাজ ও license লিখুন।
- CI-তে license চেক (`composer licenses` আর npm-এর license checker): allowlist-এর বাইরের কিছু এলে CI লাল।
- ফ্রি template বা অন্য কোথাও থেকে কোড/markup নিলে: license যাচাই, আর উৎস ও license `THIRD_PARTY_NOTICES`-এ। পেইড template-এর CSS, markup বা ছবি কখনো কপি নয়, "অনুপ্রেরণা" হিসেবেও না।
- এখনকার মূল stack-এর সব অংশ এই নিয়মে পড়ে: Laravel, Inertia, Vue, Tailwind, shadcn-vue, Reka UI, TanStack Table, Pest, Larastan, Horizon, Reverb, predis (MIT); lucide আইকন (ISC); Inter ও Noto Sans Bengali (SIL OFL)।
