# সম্পূর্ণ Task List (অবস্থা: ২০২৬-১২-০৬, Phase 1 কোড-সম্পূর্ণ; বাকি শুধু deployment-নির্ভর ও পিছিয়ে-রাখা আইটেম)

চিহ্ন: [x] শেষ · [~] আংশিক · [ ] বাকি। বিস্তারিত বর্ণনা [02-roadmap.md](02-roadmap.md)-এ।

## Phase 1: Foundation Kernel
- [x] Laravel 13 / PHP 8.6 প্রকল্প, Vue starter kit, Pint/Larastan/Pest/vue-tsc, CI ফাইল
- [x] Central DB, tenant provisioning (৬ ধাপ, idempotent)
- [x] নিজস্ব tenancy লেয়ার ও isolation টেস্ট (HTTP, queue, cache)
- [x] Money/Ledger কর্নেল
- [x] Event outbox
- [x] Settings registry
- [x] Permission ইঞ্জিন (roles, scopes, limits, step-up, approval, audit)
- [x] Envelope encryption (rotation, re-encrypt, crypto-shredding)
- [x] Auth লগইন (lockout, session-tenant bind, forced password change)
- [x] UI শেল (sidebar, dashboard, Teal-Slate theme, light/dark)
- [x] User ব্যবস্থাপনা (staff তৈরি, disable/enable, admin password reset, step-up পুনঃযাচাই, plan-অনুযায়ী staff সীমা) ও অডিট লগ পেজ
- [ ] 2FA, OTP, ডিভাইস নিবন্ধন, token abilities (সিদ্ধান্ত: প্রথম release পর্যন্ত লাগবে না; release-এর পরে)
- [x] API কর্নেল: RFC 7807, `Idempotency-Key`, cursor pagination, rate limit (tenant-ভিত্তিক সেটিং), correlation id, OpenAPI জেনারেশন + CI চেক
- [x] SaaS plan/subscription/usage snapshot ও read-only মোড (টাকা-প্রবেশ ও reactivation রুট খোলা), feature flag
- [x] `operating_mode` (shadow/live), `SideEffectGuard`, `shadow_command_log`, audited মোড-বদল
- [x] Central admin (আলাদা host ও guard, ভূমিকা-ভিত্তিক) ও impersonation (read-only, ৩০ মিনিট, এক-বার-ব্যবহারযোগ্য লিংক, tenant audit-এ দৃশ্যমান)
- [x] i18n (bn/en), টাইমজোন, বাংলা ফন্ট স্ট্যাক, সংখ্যা/তারিখ ফরম্যাট (মেনু ও প্রধান পেজ বাংলায়; বাকি পেজ মডিউলের সাথে)
  - [x] **ভাষা পালিশ:** `lang/bn.json` ~১১৭০ এন্ট্রি, স্বাভাবিক কথ্য-ঘেঁষা বাংলায় নতুন করে লেখা (স্টাফ, রোল, সেভ করুন, টাকা নিন ইত্যাদি)। বাংলা বাক্যে সংখ্যা 0-9 লেখা; পেজ ISP-র `ui.numerals` অনুযায়ী বদলে দেখায়
  - [x] **ইংরেজি/বাংলা সুইচ:** প্রতিটি ব্রাউজার নিজের ভাষা বেছে নেয় (`POST /language`, কুকি `isp_lang`, ISP-র ডিফল্টের ওপরে); বোতাম আছে লগইন, স্টাফ হেডার, রিসেলার ও কালেক্টর হেডারে; ইংরেজি বাছলে সংখ্যাও 0-9
  - [x] সার্ভার থেকে আসা ত্রুটি ও flash বার্তা (~৩০০) বাংলায়: `HandleInertiaRequests` এক জায়গায় `__()` দিয়ে অনুবাদ করে; সংখ্যা-যুক্ত বার্তা `:placeholder` ধরনের
  - [x] সেটিংস পাতায় ~১০০ সেটিংয়ের মানুষের-পড়ার-মতো নাম ও অপশন (দ্বি-ভাষা, `resources/js/lib/settingLabels.ts`); কোড ছোট ধূসর লেখায়
  - [x] guard test `LocaleBrandingTest`: কোনো `t('…')`/`__('…')`-এর বাংলা না থাকলে, placeholder হারালে বা বাংলা অঙ্ক ঢুকলে ফেল
  - [ ] বাকি: central/রেজিস্ট্রেশন/হোম পাতা (সরাসরি বাংলা লেখা), কিছু ডেটা-লেবেল (যেমন টাকার অ্যাকাউন্টের নাম "Collector …") (SMS টেমপ্লেট একটি সংস্করণেই থাকবে, সিদ্ধান্ত হয়েছে)
  - [x] Platform admin (`admin.isp.test`): ড্যাশবোর্ড (ISP সংখ্যা, MRR, কাস্টমার ট্রেন্ড, মেয়াদ-শেষ তালিকা, সিস্টেম হেলথ), Plans পাতা (তৈরি/বদল), প্ল্যান বদল ও subscription বাতিল, Audit log পাতা
  - [x] Platform admin: সাইডবার, platform staff ব্যবস্থাপনা, নিজের পাসওয়ার্ড বদল, subscription পেমেন্টের ইতিহাস
  - [ ] Platform admin বাকি: ISP-র suspend/terminate, ISP-ভিত্তিক ব্যবহার-সীমা সতর্কতা, চালান/ইনভয়েস ইতিহাস
- [~] Observability: structured JSON log + correlation_id + `/health` হয়েছে। **বাকি (deployment):** error tracking (Sentry), Horizon (শুধু Linux), মেট্রিক ড্যাশবোর্ড
- [x] Per-tenant backup/restore (ডেটা-key সহ, checksum, অন্য ISP-র ব্যাকআপ প্রত্যাখ্যান)
- [x] Tenant-প্রতি queue concurrency সীমা, scheduler fan-out `tenants:run`
- [~] `central` cache store ও `money_accounts` হয়েছে। **বাকি:** Broadcast channel auth (Reverb আসার সময়, Phase 7a)
- [x] `ledger:verify` জব, events/idempotency retention pruning
- [~] Permission ইন্টিগ্রেশন: Gate, ScopedQuery, feature flag, field masking, data_access_logs, platform matrix, `expireOverdue` শিডিউল হয়েছে। **বাকি:** reseller/customer matrix (Phase 6/7a), approval নোটিফিকেশন (SMS/মেইল থাকলে)
- [ ] আরও encrypted column নিবন্ধন (মডিউল আসার সাথে), production master key/KMS ও rotation রানবুক
- [x] White-label ভিত্তি: tenant-ভিত্তিক accent রং, logo URL, display name (settings)
- [ ] CI GitHub-এ চালিয়ে যাচাই, জুজু `isp.test` সাইট PHP 8.6 সেটআপ, git commit
- [x] পুরনো central `users` migration পরিষ্কার (শুধু `sessions` থাকল)

## Phase 2: ISP Core ও Migration v1
- [x] Branch/Zone/POP (UI সহ) ও ইউজার/রোল UI (৯ রোল, স্কোপসহ role, কাস্টম role)
- [x] কাস্টমার: প্রোফাইল, স্ট্যাটাস+ইতিহাস, সার্চ, scope-সীমিত তালিকা, ট্যাগ, payment numbers, KYC আপলোড/অনুমোদন (খোলা অডিটে)
- [x] `connections`, প্যাকেজ ও effective-dated দাম, PPPoE username unique
- [x] Customer ID/ইনভয়েস নম্বর (`number_sequences`, লক-সহ, বার্ষিক রিসেট)
- [x] Admin শেল: কাস্টমার লিস্ট/ডিটেইল, connection পেজ, হেডারে global search, নেভিগেশন
- [x] Migration v1: Excel/CSV, ম্যাপিং UI, normalize (ফোন/বাংলা সংখ্যা/তারিখ/টাকা), dry-run + ত্রুটি CSV, chunked idempotent commit, বকেয়া `migration_balances`-এ, undo; ১০ হাজার সারি ~৩৫ সেকেন্ড। বাকি: রাউটার-ভিত্তিক username_scope ব্যতিক্রম, Bijoy রূপান্তর, রিসেলার ম্যাপ, reconcile রিপোর্ট
- [x] পূর্ণ ডেটা এক্সপোর্ট (কাস্টমার+connection CSV, step-up ও অডিট)
- [x] Settings UI ও প্রিসেট
- [x] Business Target (অগ্রগতিসহ), Discount plan কাঠামো

## Phase 3: Network Layer ও Shadow
- [x] VPN/tunnel, `router_tunnels`, provisioning স্ক্রিপ্ট, health (concentrator নিজে এখনো নেই; handshake আসে `recordHandshake` দিয়ে)
- [x] `NetworkDriver`, MikroTik driver (API client written, not yet run against a real router), FakeDriver
- [x] Router CRUD, circuit breaker, fail-open
- [x] `network_commands` outbox
- [x] PPPoE secret/profile/pool সিঙ্ক, সেশন মনিটর, `session_history`, usage (usage এখন শুধু sessions/online_seconds; bytes নয়)
- [x] Read-only discovery
- [x] CGNAT/NAT লগ (deterministic মোড; syslog মোড ও retention/আর্কাইভ বাকি)
- [x] ShadowModeGuard, `write_owner`, shadow_command_log
- [x] Reconciliation জব ও রিপোর্ট
- [x] Router snapshot ও rollback
- [x] নেটওয়ার্ক UI (routers, router detail, IP log; online-sessions আলাদা পেজ নেই)

## Phase 4: Billing, Payments, SMS
- [x] সাইকেল/proration/VAT/রাউন্ডিং (calendar/anniversary/custom_day, ৪ proration মেথড, VAT exclusive/inclusive, none/১/৫/up রাউন্ডিং; consolidated মোড বাকি, এখন per_connection)
- [x] ইনভয়েস-ভিত্তিক বিলিং, credit note, void, write-off, ছাড় (write-off-এর পরে আদায়সহ; late fee আলাদা ইনভয়েস; ছাড়ের জন্য সার্ভিস আছে, আলাদা UI নেই)
- [x] আয় স্বীকৃতি জব (revenue_schedule, UNEARNED → REVENUE; `billing.recognize` দৈনিক)
- [x] কর: VAT, উৎসে কর কর্তন (AIT/VDS পেমেন্টে; সার্টিফিকেট verify/reject UI ও VDS সমন্বয় বাকি)
- [x] Recharge মডেল (উদাহরণ ৮–১৩ পরীক্ষিত; EvaluateExpiry/hold Phase 5)
- [x] `PaymentService::receive`, reversal, refund (idempotent, partial/overpay নীতি, target connection; রিসেলার wholesale/margin পোস্টিং Phase 6)
- [x] `money_accounts`, কাউন্টার teller session, রসিদ (collector settlement বাকি)
- [x] `incoming_payments`, MatchingEngine, unmatched কিউ
- [x] SMS-forward অ্যাপ, parser (bKash/Nagad), ব্যালান্স-চেইন (সার্ভার দিক ও `POST /api/v1/sms-forward`; Android অ্যাপ নিজে বাকি; HMAC স্বাক্ষর বাকি, এখন শুধু ডিভাইস টোকেন)
- [x] স্টেটমেন্ট CSV reconcile
- [x] SMS সিস্টেম (gateway interface, বাংলা টেমপ্লেট, outbox, ক্রেডিট; আসল gateway অ্যাডাপ্টার নেই, ডিফল্ট NullGateway; ক্রেডিট tenant-লোকাল, central বিক্রি পরে)
- [x] Billing conversion, reminder সময়সূচি (conversion সার্ভিস + টেস্ট, UI নেই)
- [x] বিলিং/পেমেন্ট UI (ইনভয়েস, পেমেন্ট, unmatched, SMS, রিপোর্ট)
- [x] Income/Statement রিপোর্ট (Expense রিপোর্ট বাকি: expenses মডিউল এখনো নেই)

## Phase 5: Service Automation
- [x] `connection_holds`, ServiceStateResolver, reevaluate
  - বিশুদ্ধ resolver (সব hold-সংমিশ্রণ টেস্টেড), `ConnectionStateService` একক প্রবেশদ্বার: transaction-এ hold → level → `state_version` → `connection_events` → `network_commands` (priority, supersede) → SMS। runner পুরোনো version-এর কমান্ড চালায় না; sync_status in_sync/pending/failed/unknown।
- [x] Escalation ladder, EvaluateDue/Expiry, reactivation
  - `suspend.action` preset + `suspend.escalate_after_days`; `SuspensionSweep` (due/expiry, run_key দিয়ে দিনে একবার), `Reactivation` (full/min_percent/any, deferral শেষে ladder নতুন করে, অন্য hold থাকলে SMS), `PaymentCompleted/RechargeApplied/InvoiceIssued` consumer। বাকি: `InvoiceAdjusted` ট্রিগার নেই (credit note/void পরের রাতের রানে ধরা পড়ে); `reactivate.fee_minor` ও `terminate` ফ্লো বানানো হয়নি (শুধু প্রার্থী-তালিকা); `suspend.scope=customer` নেই।
- [x] Promise-to-pay, exemptions, pause/resume
  - promise (সীমা: max_days, max_per_month, role limit), exemption (কারণ+মেয়াদ বাধ্যতামূলক, skip/notify_only), pause (max_days, resume তারিখে স্বয়ংক্রিয়, recharge-এ দিন ফেরত)। বাকি: pause ফি ও ইনভয়েস-মডেলে ফেরার পর prorate নেই (বিরতিতে বিল শুধু বন্ধ থাকে)।
- [x] নিরাপত্তা বেষ্টনী (blast-radius, ingestion-health, outage-pause)
  - blast-radius (শেষ ৩ রানের গড় ±৩০%, ইতিহাস না থাকলে ১০%, ন্যূনতম ৫), held_for_approval + প্রিভিউ + approve/cancel, ingestion gate (forwarder অফলাইন/chain broken, ৪৮ ঘণ্টা পরে gate ছাড়ে), unmatched-skip (সর্বোচ্চ ২ রান), warning-guard (সর্বোচ্চ ২ রান), outage, weekdays_off, dry-run, "কাল কারা সীমিত হবে" তালিকা। বাকি: ingestion পরিধি এখন "গত ৯০ দিনে ঐ অ্যাকাউন্টে পেমেন্ট করেছে" দিয়ে আনুমানিক; owner-এর স্পষ্ট সিদ্ধান্ত UI নেই; `suspend.time_of_day` প্রতি ISP নয় (scheduler-এ সবার জন্য ১০:০০)।
- [x] Walled garden ও "বিল দিন" পেজ (পেজ অংশ)
  - signed লিংক (লগইন ছাড়া) দেখায় কত বাকি, কোথায় পাঠাতে হবে, "আমি পেমেন্ট করেছি" → ticket; SMS-এ `{pay_url}`। বাকি (আসল ডিভাইস লাগবে): রাউটার-সাইড restricted profile-এর allowlist/রিডাইরেক্ট, captive-portal, NAT-এর পেছনে টোকেন/OTP দিয়ে কাস্টমার চেনা।
- [x] ন্যূনতম Ticket
  - খোলা/assign/মন্তব্য/বন্ধ, কাস্টমারের "পেমেন্ট করেছি" থেকেও ticket। বাকি: SLA, ফাইল সংযুক্তি, ইনস্টলেশন/technician কাজ (Phase 6)।
- [x] প্যাকেজ বদল
  - immediate (বাকি দিনের পার্থক্য ইনভয়েসে, প্রিভিউসহ) ও next_cycle (`scheduled_package_changes`, পরের ইনভয়েসে নতুন দাম + `priced_invoice_id`, তারিখে প্রয়োগ), min_interval, বকেয়া থাকলে upgrade বন্ধ। বাকি: downgrade-এ ক্রেডিট দেওয়া হয় না (শুধু ধনাত্মক পার্থক্য বিল হয়), ইনভয়েস হয়ে যাওয়া scheduled change বাতিলে credit note স্বয়ংক্রিয় নয়।
- [x] ম্যানুয়াল hold, force-sync, টাইমলাইন UI
  - কাস্টমার-সংযোগ পেজে "সার্ভিস" বক্স: কেন (chips), পরে কী, sync ব্যাজ, ব্লক/আনব্লক, promise, pause/resume, exempt, প্যাকেজ বদল, force sync, টাইমলাইন; `/admin/service` ওভারভিউ। বাকি: `abuse_legal` (dual approval) UI নেই; তালিকায় Restricted/Disabled ফিল্টার নেই।
- [x] SMS টেমপ্লেট (restrict/disable/reactivate)
  - `pre_restrict_warning, restricted, disabled, reactivated, partial_restore, blocked_other_reason, promise_noted` (বাংলা, ISP নিজে বদলাতে পারে)। "বকেয়া" লেখা SMS শুধু বিলিং কারণে যায়, স্টাফ-ব্লকে নয়।

## Phase 6: Reseller, Collector ও Pilot
- [x] **ISP রেজিস্ট্রেশন ও অনবোর্ডিং (UI থেকে, approve-based)** — `/register` → ইমেইল verify → admin approve → provisioning → ট্রায়াল ও ওয়েলকাম মেইল। ব্রাউজারে end-to-end যাচাই হয়েছে (NetZone, `netzone.isp.test`)
  - [x] `tenant_applications` (central): নাম, slug, owner নাম/ফোন/ইমেইল, পাসওয়ার্ড hash, status (`pending_email → pending_review → approved/rejected → provisioning → active/failed`), reject কারণ
  - [x] পাবলিক `isp.test/register` ফর্ম: slug লাইভ যাচাই (ডুপ্লিকেট + reserved), rate limit (৫/১০ মিনিট), honeypot। বাকি: CAPTCHA (আসল ট্রাফিক এলে)
  - [x] ইমেইল verification (৩ দিন বৈধ, একবার ব্যবহারযোগ্য) লিংক (verify না হলে review তালিকায় আসে না)
  - [x] Admin "আবেদন" পাতা: তালিকা, বিস্তারিত, approve / reject (কারণসহ), audit log। approve/reject শুধু platform `owner` (`tenants.manage`); support শুধু দেখতে পারে
  - [x] Approve → `TenantRegistrar` → `ProvisionTenantJob`; ধাপভিত্তিক লাইভ স্ট্যাটাস (tenant record, `{slug}.isp.test` domain, DB+user, migration, owner অ্যাকাউন্ট); ব্যর্থ হলে কারণ + "আবার চেষ্টা" (শেষ হওয়া step বাদ যায়)
  - [x] ISP-কে ইমেইল: approve হলে লগইন লিংক, reject হলে কারণ
  - [x] `php artisan tenant:create {name} {slug} {owner-email}` (ডেভ/সাপোর্টের জন্য, একই registrar ব্যবহার করে)
  - [x] নতুন tenant `shadow` mode + সবচেয়ে সস্তা active plan-এর ট্রায়াল। **নোট:** লোকাল-এ প্রতিটা নতুন `{slug}.isp.test`-এর জন্য hosts entry (বা wildcard DNS) লাগে; প্রোডাকশনে wildcard DNS+SSL; approve-এর পর provisioning চলতে **queue worker** (`php artisan queue:work`) চালু থাকতে হবে। বাকি: প্ল্যান বাছাই UI, `trial_days` প্রতি-আবেদনে
  - [x] Isolation test (`TenantApplicationTest`, ৮টি): আবেদন → verify → approve → owner পাসওয়ার্ড, ট্রায়াল, মেইল; duplicate/reserved slug, honeypot, reject, unverified approve, `tenant:create`। বাকি: retry-after-failure পাথের স্বয়ংক্রিয় test
- [x] **পাবলিক হোম/মার্কেটিং পেজ (`isp.test`)** — `Home.vue`, ডেস্কটপ ও মোবাইলে ব্রাউজারে যাচাই হয়েছে — ইউনিক ডিজাইন, বাংলা-first, "রেজিস্টার করুন" ও "লগইন" বাটন (উপরের রেজিস্ট্রেশনে যায়)
  - [x] বিষয়বস্তু শুধু **আসলে যা বানানো হয়েছে** তা থেকে (docs/01 B. Differentiator + Phase 1–5 ফিচার): ভুল-কাটা ঠেকানো suspend নিরাপত্তা বেষ্টনী (blast-radius, ingestion gate, promise, exemption), টাকা পয়সার হিসাব পয়সায় (ledger, double-entry), প্রতি ISP-র আলাদা ডাটাবেস, shadow mode (ঝুঁকিহীন migration), SMS-forward পেমেন্ট মিলানো, "বিল দিন" পেজ, অডিট লগ, maker-checker/permission
  - [x] সেকশন (হিরো + উদাহরণ রান-কার্ড, ৬ গার্ড, যাত্রা, ৬ ফিচার, ৩ ধাপ, নিরাপত্তা, শীঘ্রই, FAQ, CTA + "আপনার ঠিকানায় লগইন"): হিরো, কেন আমরা (সুবিধা), ফিচার গ্রিড, কীভাবে কাজ করে (রেজিস্টার → approve → চালু), নিরাপত্তা/ডাটা আলাদা, প্রাইসিং (প্ল্যান ঠিক হলে), FAQ, যোগাযোগ, ফুটার
  - [x] অন্য সফটওয়্যারের সাথে তুলনা: নাম ধরে কিছু নেই; "সাধারণ টাইমার-ভিত্তিক সাসপেন্ড" পদ্ধতির সাথে পার্থক্য; হিরোর কার্ড "উদাহরণ" লেবেলে, নম্বর বানানো; নাম ধরে দাবি নয়; শুধু যাচাইযোগ্য ফিচার-তুলনা (docs/01-এর নোট অনুযায়ী প্রতিযোগী তথ্য সাধারণ জ্ঞান, ডেমো দেখে যাচাই ছাড়া নাম লেখা যাবে না); যে ফিচার এখনো হয়নি (gateway, portal, ইত্যাদি) "শীঘ্রই" লেবেলে
  - [~] রেসপন্সিভ (মোবাইল-first, ওভারফ্লো নেই ✓), OG/description meta ✓। **বাকি:** dark mode যাচাই, ইংরেজি টগল, OG ছবি, মোবাইলে মেনু, প্রাইসিং সেকশন (প্ল্যান ঠিক হলে), dark/light, দ্রুত লোড, SEO meta + OG, বাংলা ফন্ট; ইংরেজি টগল পরে
  - [~] ব্রাউজারে মোবাইল/ডেস্কটপ যাচাই ✓; কনটেন্ট এখন `Home.vue`-তে সরাসরি বাংলা (`lang/bn.json`-এ নয়, ইংরেজি টগলের সময় সরানো হবে); test: `HomePageTest`
- [~] **রিসেলার (এজেন্ট, `reseller_wallet` মোড, এক স্তর)** — ডেমোতে ব্রাউজারে end-to-end যাচাই (রিসেলার → রেট → কাস্টমার assign → top-up → দ্বিতীয়জনের অনুমোদন → রিচার্জ → statement)
  - [x] `resellers`, `reseller_package_rates`, `reseller_topups`; `/admin/resellers` (তালিকা, বিস্তারিত, ক্রেডিট সীমা, কম-ব্যালান্স সতর্কতা, suspend)
  - [x] Wallet = `RESELLER_WALLET` ledger; top-up maker-checker (অনুরোধকারী নিজে অনুমোদন করতে পারে না), একই bKash trx দুইবার নয়; passbook statement
  - [x] রিসেলার রিচার্জ (docs/10 §২০.৬): wholesale রিসেলার wallet থেকে কাটে, ISP-র আয় শুধু wholesale; ক্রেডিট সীমা, নিজের কাস্টমার, রেট, active রিসেলার যাচাই; উল্টানো (void) সম্ভব; `ResellerFundsLow` ইভেন্ট
  - [x] Test: `ResellerTest` (৬টি)
  - [x] **রিসেলার পোর্টাল (`/reseller`)**: রিসেলারের নিজস্ব লগইন (staff role ছাড়া; `reseller_users` টেবিলই একমাত্র দরজা), owner/staff দুই ধরন — owner: wallet, টপ-আপ অনুরোধ, রিচার্জ; staff: শুধু দেখা ও রিচার্জ। লগইনের পর সরাসরি পোর্টালে; `/admin/*` 403। ISP স্টাফ আগের পাতায় লগইন তৈরি/বন্ধ/পাসওয়ার্ড-রিসেট করে। রিসেলার টপ-আপ চাইলে কোন অ্যাকাউন্টে টাকা এসেছে তা স্টাফ অনুমোদনের সময় বাছে। Test: `ResellerPortalTest` (৭টি); ডেমোতে ব্রাউজারে যাচাই
  - [x] **রিসেলারের নিজের কাস্টমার ও suspend**: ISP প্রতি রিসেলারে `can_create_customer` / `can_suspend` চালু করে (ডিফল্ট বন্ধ)। রিসেলার শুধু নিজের রেট-থাকা প্যাকেজে কাস্টমার+লাইন নিবন্ধন করে; লাইন `pending` থাকে, ISP ইনস্টলের পর চালু করে। suspend/unsuspend আলাদা hold (`reseller_suspend`) — ISP-র নিজের block রিসেলার তুলতে পারে না, রিচার্জেও suspend ওঠে না। Test: `ResellerPortalTest` (এখন ৯টি); ডেমোতে ব্রাউজারে যাচাই
  - [ ] **বাকি:** রিসেলারের কাস্টমার সম্পাদনা, প্যাকেজ বদল, নিজের দাম ঠিক, SMS, ব্র্যান্ডিং, রিপোর্ট, sub-reseller লগইন (SR), `reseller.can_*` সেটিংস, রিসেলার লগইনে 2FA/লকআউট নীতি আলাদা করা, পোস্টপেইড ইনভয়েসে রিসেলার (চ্যানেল A/B, margin পোস্টিং, `deduct_on=invoice`), VAT-যুক্ত প্যাকেজে রিসেলার রিচার্জ (হিসাবরক্ষকের সিদ্ধান্ত, ব্লকার #২৬ — এখন সরাসরি প্রত্যাখ্যান), `wholesale_prepaid`/`isp_direct` মোড, কমিশন (`reseller_commissions`), wallet adjust, low-balance নীতি (`block_new`/`suspend_customers`), sub-reseller, রিসেলার-ভিত্তিক settings UI
- [~] Collector অ্যাপ (**PWA, এই Laravel অ্যাপেই**; কাগজের রসিদ লাগবে না — সিদ্ধান্ত ২০২৬-১২-০৬)
  - [x] **ডিভাইস বাঁধা:** `user_devices` (secret শুধু ফোনের httpOnly cookie-তে, DB-তে hash); ফোন অনুরোধ → ISP অনুমোদন (নিজের ফোন নিজে নয়) → `/collector` খোলে; হারালে বন্ধ করলে সাথে সাথে দরজা বন্ধ; একজনের সর্বোচ্চ ৩টি ফোন; অন্যের secret কাজ করে না। অনুমতি `collector.use`, `devices.manage`; ISP-র পাতা `/admin/devices`। Test: `DeviceBindingTest` (৩টি); ডেমোতে ব্রাউজারে যাচাই
  - [x] release-এ নতুন permission পুরনো ISP-র role-এ পৌঁছায় (`tenants:migrate` এখন `PermissionSync` চালায় ও cached rights মোছে)
  - [x] **Collector backend + স্ক্রিন**: ISP কালেক্টর যোগ করে (নগদ সীমা, আলাদা `collector` cash account), কাস্টমার বরাদ্দ (রুটসহ) — `/admin/collectors`। কালেক্টরের ফোনে (`/collector`): হাতে নগদ বনাম সীমা, নিজের কাস্টমার ও বকেয়া, নগদ নেওয়া (idempotent `client_uuid`; সীমা ছুঁলে বন্ধ), আজকের তালিকা, নগদ জমা (settlement)। ISP-র দ্বিতীয় ব্যক্তি drawer/bank বেছে অনুমোদন করে (Dr drawer / Cr collector cash; ৳ কম আনলে বাকিটা কালেক্টরের হাতেই থাকে) বা আপত্তি জানায়। `collector/sync` (অফলাইন ব্যাচ, প্রতি লাইন আলাদা, একই ব্যাচ দুবার = একই উত্তর, ৭২ ঘণ্টার বেশি পুরনো নয়) হয়ে আছে। Test: `CollectorTest` (৫টি); ডেমোতে ব্রাউজারে যাচাই (৳৩০০ নেওয়া, সীমায় আটকানো, ৳২৯০ জমা, অনুমোদন → হাতে ৳১০)
  - [ ] **বাকি (অফলাইন PWA পরে, সিদ্ধান্ত হয়েছে):** ফোনে অফলাইন কিউ (IndexedDB) + service worker + manifest (ইনস্টলযোগ্য PWA), ফোনে `collector/sync` চালানো, রুট-ভিত্তিক দিন/বার, কালেক্টরের ছাড় (`collector.can_give_discount`), ফোন নম্বর মাস্কিং সিদ্ধান্ত (ব্লকার: কালেক্টর কি পূর্ণ নম্বর দেখবে?), কালেক্টর রিপোর্ট, দিনের শেষে settlement রিমাইন্ডার
- [ ] Technician অ্যাপ (মৌলিক)
- [~] Maker-checker UI, role limits UI, access-review
  - [x] `/admin/approvals`: সীমার বাইরের **refund** ও **promise-to-pay** অনুরোধ হয়ে জমা হয়; যার সীমা বেশি তিনি কারণ লিখে অনুমোদন দিলে কাজটা তখনই হয় (refund-এ step-up), না করতে বা নিজের অনুরোধ ফিরিয়ে নিতে পারে। Test: `ApprovalDeskTest`
  - [x] রোল পাতায় সীমা (ফেরত ৳, promise দিন, ছাড় %, backdate দিন) বদলানো যায়, system রোলেরও
  - [ ] বাকি: অন্য কাজ (ছাড়, reversal, write-off, `abuse_legal`, bulk SMS) approval-এ যুক্ত করা, অনুমোদনকারীকে নোটিফিকেশন, access-review রিপোর্ট
- [ ] Migration cutover টুল ও rollback
- [ ] অনবোর্ডিং, demo tenant (ভিডিও পরে, সিদ্ধান্ত হয়েছে)
- [ ] পাইলট #১ ও #২

## Phase 7a / 7b / 8 / 9
- [~] 7a: অনলাইন gateway (SSLCommerz ও bKash checkout+webhook হয়েছে; Nagad checkout, refund, settlement মিলানো বাকি) (সিদ্ধান্ত: প্রতি ISP নিজের merchant অ্যাকাউন্ট ও credential বসাবে, encrypted; সরাসরি ISP-র অ্যাকাউন্টে টাকা; SSLCommerz, bKash, Nagad একই adapter কাঠামোয়; webhook প্রতি ISP-র আলাদা, test payment দিয়ে যাচাই), Customer Portal/PWA, পূর্ণ Ticket/SLA, রিয়েলটাইম ড্যাশবোর্ড, outage ডিটেক্টর, BTRC/IP-log কমপ্লায়েন্স, রিপোর্ট/এক্সপোর্ট
- [ ] 7b: Inventory, সরল Accounting/HR, OLT/ONU (SNMP), Network Diagram, Hotspot, multi-vendor NAS/RADIUS; parity ≥ ৯০%
- [ ] 8: রেফারেল/loyalty, analytics, WhatsApp বট, auto service credit, webhook/Public API, white-label/custom domain, partner প্রোগ্রাম
- [ ] 9: পেন-টেস্ট, লোড টেস্ট, ১২ মাস regression, failure drill, backup/restore ড্রিল, রানবুক, আইনি নীতি, SaaS প্রাইসিং, GA গেট
