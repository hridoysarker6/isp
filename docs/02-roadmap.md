# Roadmap (হালনাগাদ: ১৪টি ডিজাইন ডকের ভিত্তিতে)

> সময়ের সংখ্যা **মোটামুটি অনুমান** (২–৩ ডেভেলপার + ১ UI ডিজাইনার ধরে)। বাস্তব গতি দল, অভিজ্ঞতা ও সিদ্ধান্তের দেরির ওপর নির্ভর করে। প্রথম ২ ফেজ শেষে নিজেদের গতি মেপে বাকিটা পুনর্মূল্যায়ন করুন।
> ডকসূচি: [00-README.md](00-README.md)

## ১. মূল কাঠামো ও যুক্তি

### ১.১ আগের প্ল্যান থেকে যা বদলেছে
| বিষয় | আগে | এখন | কারণ |
|---|---|---|---|
| ভিত্তি | সরাসরি ফিচার | **Foundation Kernel** আলাদা ফেজ (ledger, outbox, settings, permission, idempotency) | বাকি সবকিছু এগুলোর ওপর দাঁড়ায়; পরে বসানো ব্যয়বহুল |
| Migration | Phase 2-এর একটি লাইন | নিজস্ব ট্র্যাক: import (P2) → read-only discovery ও shadow (P3) → cutover (P6) | switch করানোর মূল অস্ত্র |
| Payment/SMS | Phase 6 | **Phase 4**, আর SMS-forward অনলাইন gateway-র আগে | ছোট ISP-র বাস্তবতা ও merchant অনুমোদনের দেরি |
| বিলিং ধরন | prepaid/postpaid | `prepaid_invoice`, `postpaid`, **`recharge`** | আপনার "পেমেন্টে মেয়াদ বাড়ে" নিয়ম |
| Suspension | "অটো suspend" | holds + resolver + ladder + নিরাপত্তা বেষ্টনী | ভুল-কাটা সবচেয়ে ব্যয়বহুল ঝুঁকি |
| Reseller/Collector | Phase 6 (শেষের দিকে) | MVP-র আগে (P6) | বাজারে মূল কাঠামো |
| Parity মডিউল | নেই | GA-র আগে বাধ্যতামূলক তালিকা; পাইলটের জন্য "Pilot parity subset" | পুরোনো সফটওয়্যার-ইউজার ফেরত না যাওয়ার শর্ত |
| রিভিউ (২০২৬-১২-০৫) | — | রাউটার-সংযোগ (VPN), আর্থিক cutover এক তারিখে, shadow-এ সব side-effect বন্ধ, recharge লিক বন্ধ, আয় স্বীকৃতি, money accounts, P7 দুই ভাগে | loophole রিভিউ (প্রকল্পের বাইরের `plan-review.md`) |

### ১.২ Milestone
| MS | নাম | কখন | মানে |
|---|---|---|---|
| **M0** | Discovery শেষ | P0 | সিদ্ধান্ত-ব্লকার মীমাংসিত, merchant আবেদন জমা, ১৫+ ISP ইন্টারভিউ |
| **M1** | Internal Alpha | P5 শেষ | ডেমো tenant-এ: কাস্টমার→বিল/রিচার্জ→পেমেন্ট (SMS-forward)→অটো suspend/reactivate (fake driver + CHR ল্যাব) |
| **M2** | Pilot Ready | P6 শেষ | পাইলট #১ **greenfield/খুব ছোট ISP** (migration ছাড়া; বিলিং, পেমেন্ট, suspend দ্রুত যাচাই) লাইভ; পাইলট #২ **switcher** shadow → আর্থিক cutover → রাউটার wave; রিসেলার ও collector ব্যবহারযোগ্য |
| **M3** | Beta | P7a শেষ | অনলাইন gateway, পোর্টাল, ticket+SLA, BTRC রিপোর্ট; ১০টি ISP পর্যন্ত |
| **M4** | GA | P9 শেষ (P7b-র পরে) | parity সম্পূর্ণ, নিরাপত্তা/লোড/ব্যাকআপ গেট পাস, সাপোর্ট প্রক্রিয়া চালু |
> কৌশল (06 ডক §১): greenfield আগে। তাই M2 shadow-cutover-এর ওপর আটকে থাকে না; switcher পাইলট সমান্তরালে চলে।

### ১.৩ সমান্তরাল ট্র্যাক
| ট্র্যাক | কাজ |
|---|---|
| **A. Backend** | ফেজ অনুযায়ী (Laravel, Service/Repository, events) |
| **B. UI/UX** | ডিজাইন সিস্টেম → admin শেল → স্ক্রিন; বাংলা/ইংরেজি; মকআপ (05 ডক) থেকে বাস্তব |
| **C. Mobile** | PWA/Flutter সিদ্ধান্ত → SMS forwarder (native Android, P4) → collector → technician → customer। **দলে একজন Android/Flutter ডেভেলপার** (P3 থেকে), নয়তো forwarder ছাড়া সব PWA; Bluetooth থার্মাল প্রিন্ট লাগলে collector native |
| **D. Network/Infra** | RouterOS CHR ল্যাব, **VPN concentrator ও tunnel provisioning** (P3-এর আগে প্রস্তুত), CI/CD, স্টেজিং, মনিটরিং, backup, key management (KMS) |
| **E. ব্যবসা/Compliance** | merchant আবেদন, SMS gateway চুক্তি, VAT/আইনি, পাইলট ISP, প্রাইসিং |

## ২. Phase 0: Discovery ও প্রস্তুতি (সমান্তরাল, ২–৪ সপ্তাহ, কোডের আগে ও সাথে)
**লক্ষ্য:** যে সিদ্ধান্ত ছাড়া কোড ভুল দিকে যায়, সেগুলো বন্ধ করা; দীর্ঘ-অপেক্ষার আবেদনগুলো আগে ছাড়া।
- [ ] ১৫–২০ জন ISP মালিক/অপারেটর ইন্টারভিউ (প্রশ্নতালিকা: 06 ডক §১১)
- [ ] ২–৩টি পুরোনো সফটওয়্যারের আসল এক্সপোর্ট নমুনা ও ডেমো (স্ক্রিনশটের সফটওয়্যারটি সহ)
- [ ] ১–২টি **পাইলট ISP** চিহ্নিত ও সম্মতি (ফ্রি মাইগ্রেশনের বিনিময়ে)
- [ ] **bKash/Nagad মার্চেন্ট আবেদন** (ISP-র নিজস্ব মডেল)
- [ ] SMS gateway অ্যাকাউন্ট ও মাস্কিং চুক্তি; বাংলা Unicode পরীক্ষা
- [ ] **হিসাবরক্ষক পর্যালোচনা:** VAT/ইনভয়েস ফরম্যাট, ledger ও রিসেলার পোস্টিং, উৎসে কর কর্তন (brief ও sign-off ফর্ম: [15 ডক](15-decision-pack.md) অংশ ক; সাথে 10 ডক §৫, §৮, §১১, §২০)
- [ ] আইনি পরামর্শ: ডেটা সুরক্ষা, NID সংরক্ষণ, payment aggregator প্রশ্ন (11 ডক §৪), BTRC সম্পর্কিত বাধ্যবাধকতা, **IP-log (session) retention ও আইন-প্রয়োগকারী অনুরোধের নিয়ম, BTRC রিপোর্ট ফরম্যাট**, পার্সোনাল bKash/Nagad নম্বর ব্যবসায় ব্যবহারের নীতি-ঝুঁকি, NAT log দায়, রিসেলার বৈধতা (brief: [15 ডক](15-decision-pack.md) অংশ খ)
- [ ] SMS forwarder অ্যাপ বিতরণ পথ (APK/বিকল্প) সিদ্ধান্ত; ISP-দের আসল ফোনে sideload ও SMS অনুমতি পরীক্ষা
- [ ] **রাউটার-সংযোগ জরিপ:** পাইলট ও ইন্টারভিউ করা ISP-দের RouterOS সংস্করণ (v6/v7), পাবলিক IP আছে কি, NAT মোড, VPN tunnel বসানোয় সম্মতি (ফর্ম, শুধু-পড়া কমান্ড ও সিদ্ধান্ত নিয়ম: 15 ডক §গ.১)
- [ ] **Pilot parity subset:** পাইলট ISP legacy-তে আসলে কোন মডিউল ব্যবহার করে (Complain, Stock, OLT, Employee, অনলাইন gateway…), কোনগুলো P6-এ লাগবে, কোনগুলো legacy-তে সমান্তরালে চলবে (লিখিত সম্মতি; তালিকা: 15 ডক §গ.২); সাথে নমুনা সংগ্রহ (15 ডক §গ.৩: সময়সহ পেমেন্ট, BTRC রিপোর্টের কপি, ইনভয়েস ও VAT অবস্থা)
- [x] Collector-এর রসিদ: Bluetooth থার্মাল প্রিন্টার লাগে কি না (PWA বনাম native সিদ্ধান্তে প্রভাব) → **সিদ্ধান্ত (২০২৬-১২-০৬): কাগজের রসিদ লাগবে না, তাই Collector অ্যাপ PWA (এই Laravel অ্যাপেই); native/Flutter শুধু SMS forwarder-এ।**
- [ ] Walled garden বাস্তব CPE/ব্রাউজারে পরীক্ষা পরিকল্পনা
- [x] প্রযুক্তি সিদ্ধান্ত: Admin UI Inertia + Vue 3 ([ADR-0001](adr/0001-admin-ui-inertia-vue.md)), tenancy নিজস্ব লেয়ার ([ADR-0002](adr/0002-own-tenancy-layer.md)), dev পরিবেশ Windows + jojo server ও Linux CI ([ADR-0003](adr/0003-dev-environment.md)), usage ডেটা MySQL-এ শুরু (#১২)
- [ ] প্রযুক্তি সিদ্ধান্ত বাকি: মোবাইল (Flutter/PWA, #৪)
- [ ] RouterOS ল্যাব (CHR ভার্চুয়াল রাউটার + একটি বাস্তব MikroTik)
- [ ] ব্র্যান্ড/নাম, ডোমেইন, hosting (সম্ভব হলে বাংলাদেশের ডেটা সেন্টার বিবেচনা)
- **Exit (M0):** নিচের §৪ সিদ্ধান্ত-ব্লকার তালিকার P0–P4 সারি বন্ধ (রাউটার-সংযোগ মডেল #১৮ ও পাইলট বিন্যাস #২৪ সহ); পাইলট ISP (একটি greenfield, একটি switcher) সম্মত; merchant আবেদন জমা।

## ৩. ফেজ-ভিত্তিক পরিকল্পনা

### Phase 1: Foundation Kernel (৪–৬ সপ্তাহ)
**ডিজাইন:** 03, 08, 09, 13, 14
- [ ] Laravel প্রকল্প গঠন (Vue starter kit থেকে; modular monolith: `app/Domain/{Tenancy,Customers,Billing,Payments,Network,Service,...}`), কোড নিয়ম ও টুল-কনফিগ ([16 ডক](16-code-rules.md): Pint, Larastan, Pest, ESLint/Prettier, `vue-tsc`), Linux CI; থিম টোকেন ও মৌলিক component (05 ডক §৩, ADR-0004)
- [ ] **Central DB** ও tenant provisioning (queued, idempotent): DB তৈরি→migrate→seed→admin; batched migration runner
- [ ] নিজস্ব tenancy লেয়ার ([ADR-0002](adr/0002-own-tenancy-layer.md)): domain/subdomain → tenant নির্ণয়, tenant-aware connections, isolation টেস্ট স্যুট (**HTTP + queue job + cache/lock key + storage path + Reverb চ্যানেল + scheduled command**; 03 ডক)
- [ ] PHP-FPM-এ শুরু (Octane পরে, isolation সবুজ হলে); tenant-প্রতি queue concurrency সীমা ও জবের jitter
- [ ] **Envelope encryption:** tenant data key + master key (KMS), rotation রানবুক
- [ ] SaaS plan/subscription/usage snapshot, **read-only মোড** (end-customer অপরিবর্তিত; **টাকা-প্রবেশ ও reactivation সবসময় খোলা**)
- [ ] tenant `operating_mode` (`shadow|live`) ও side-effect গার্ডের কাঠামো (SMS/gateway/network)
- [ ] Central admin, impersonation (read-only, লগ, tenant audit-এ দৃশ্যমান)
- [ ] **Money/Ledger কর্নেল:** `Money`, `mulDivRound`, accounts seed, `journals/journal_lines` append-only, `LedgerService`, party_balances, ব্যালান্স ইনভ্যারিয়েন্ট
- [ ] **Event কর্নেল:** `domain_events` outbox, dispatcher, `processed_events`, event catalog (enum+schema)
- [ ] **API কর্নেল:** RFC 7807 error, `Idempotency-Key` middleware, cursor pagination, rate limit, OpenAPI জেনারেশন
- [ ] **Settings registry:** `setting_definitions/values`, `SettingsResolver`, effective-dating, preview, audit
- [ ] **Permission ইঞ্জিন:** roles/permissions/scopes/limits, Policy+Gate+global scope, approval_requests, step-up, audit_logs
- [ ] Auth (লগইন, 2FA, OTP), ডিভাইস নিবন্ধন, token abilities
- [ ] i18n (bn/en), টাইমজোন, সংখ্যা/তারিখ ফরম্যাট
- [ ] Observability: structured log + correlation_id, error tracking, Horizon (শুধু Linux-এ; ADR-0003), মেট্রিক
- [ ] Per-tenant backup/restore স্ক্রিপ্ট
- **Exit:** (১) tenant A-র ডেটা B-তে পাওয়া অসম্ভব, সব পথে (HTTP, queue, cache, storage, চ্যানেল; স্বয়ংক্রিয় টেস্ট) (২) ledger property-test: যেকোনো ঘটনা-ক্রমে ডেবিট=ক্রেডিট; `party_balances` account+party ভিত্তিক (৩) outbox: ক্র্যাশ-পরীক্ষা পাস; কোনো consumer journal লেখে না (আর্কিটেকচার টেস্ট) (৪) permission ম্যাট্রিক্স টেস্ট জেনারেটর চালু (৫) নতুন tenant ১ মিনিটের মধ্যে প্রভিশন

### Phase 2: ISP Core ও Migration v1 (৪–৬ সপ্তাহ)
**ডিজাইন:** 05, 07, 08, 09
- [ ] Branch/Zone/POP, ইউজার/রোল ম্যানেজমেন্ট UI (৯টি টেমপ্লেট রোল, Entry Operator সহ)
- [ ] কাস্টমার (প্রোফাইল, KYC আপলোড, ট্যাগ, স্ট্যাটাস, payment numbers), সার্চ (নাম/ফোন/ID/PPPoE/IP)
- [ ] `connections` (একাধিক), প্যাকেজ ও effective-dated দাম, `billing_type/cycle` materialized কলাম; PPPoE username tenant-wide unique
- [ ] Customer ID/ইনভয়েস নম্বর ফরম্যাট (`number_sequences`)
- [ ] Admin UI শেল: নেভিগেশন (৯–১০ গ্রুপ), global search, কাস্টমার লিস্ট ও ডিটেইল (reason chips প্লেসহোল্ডার সহ)
- [ ] **Migration v1:** Excel/CSV adapter, কলাম/মান ম্যাপিং UI, normalize (ফোন/বাংলা সংখ্যা/তারিখ/Bijoy সতর্কতা), validation, **dry-run রিপোর্ট ও ত্রুটি CSV**, commit (chunked, idempotent), বকেয়া/advance `migration_balances`-এ (ledger-এ নয়; opening balance শুধু আর্থিক cut-off-এ), batch undo, username সংঘাতে `username_scope` ব্যতিক্রম; import-এ কোনো SMS নয় (`operating_mode = shadow`)
- [ ] পূর্ণ ডেটা এক্সপোর্ট (lock-in-বিরোধী)
- [ ] Settings UI (প্রিসেট: হোম ISP, পোস্টপেইড, রিসেলার-নির্ভর)
- [ ] Day-1 parity ১: Business Target, Discount মডিউল কাঠামো
- **Exit:** পাইলট ISP-র আসল Excel dry-run-এ সব ত্রুটি ব্যাখ্যাত; ১০ হাজার রেকর্ড import < নির্ধারিত সময় ও পুনঃচালনা-নিরাপদ

### Phase 3: Network Layer ও Shadow (৫–৭ সপ্তাহ)
**ডিজাইন:** 03, 07, 12
- [ ] **Router connectivity (প্রথম কাজ):** VPN concentrator, `router_tunnels` (central address plan), tunnel provisioning script (`/routers/{id}/tunnel`), minimal-privilege RouterOS API user group, `public_api` বিকল্প (API-SSL + egress IP allowlist), tunnel health ও অ্যালার্ট
- [ ] `NetworkDriver` ইন্টারফেস, **MikroTik driver** (RouterOS API; CHR-এ টেস্ট), `FakeDriver`
- [ ] Router CRUD (credential এনক্রিপ্টেড, write-only), health check, circuit breaker, per-router লক; fail-open (tunnel ডাউনে নতুন suspend নেই)
- [ ] **`network_commands` outbox**: সংস্করণ (`state_version`), sequence, priority, retry/backoff, superseded, verify-after-apply
- [ ] PPPoE secret create/update/disable/remove, profile ও pool সিঙ্ক, সেশন মনিটরিং, **`session_history` (IP লগ, বন্ধযোগ্য নয়)**, usage aggregate (`usage.collection_level`)
- [ ] **Read-only discovery** (secrets, profiles, queues, active sessions) ও legacy script/scheduler শনাক্তকরণ
- [ ] **NAT-এর পেছনের কাস্টমার:** `compliance.nat_log_mode` (রাউটার-স্তরে), ল্যাবে deterministic CGNAT (স্ক্রিপ্টে তৈরি src-nat; CPU ও নিয়ম-সংখ্যার সীমা মাপা), `cgnat_mappings`; `session_history` আর্কাইভ (`ip_log_live_days`)
- [ ] **ShadowModeGuard** + `write_owner` + `shadow_command_log`; tenant `operating_mode = shadow`-এ SMS `simulated`
- [ ] Reconciliation জব: আমাদের drift (auto_fix) বনাম **বাহ্যিক পরিবর্তন** (`revert` ডিফল্ট cutover-পরে), **`unknown_secret`** চেক, `reconcile_findings`, owner-এর দৈনিক রিপোর্ট
- [ ] Router snapshot (cutover-পূর্ব) ও rollback স্ক্রিপ্ট
- [ ] নেটওয়ার্ক UI: রাউটার তালিকা/স্বাস্থ্য, কমান্ড কিউ ও retry, অনলাইন সেশন
- **Exit:** VPN tunnel-এর মাধ্যমে বাস্তব/CHR রাউটারে সব কমান্ড লক্ষ্য-অবস্থা ভিত্তিক ও idempotent; shadow মোডে কোনো write বা SMS যায় না (প্রমাণ-টেস্ট); রাউটার/tunnel ডাউন-ফেরা সিমুলেশন পাস; হাতে-করা enable revert হয় ও owner রিপোর্টে আসে

### Phase 4: Billing, Payments, SMS (৬–৮ সপ্তাহ)
**ডিজাইন:** 10, 11, 09, 14
- [ ] সাইকেল/proration/PriceCalculator/VAT/রাউন্ডিং (উদাহরণ ১–৩ টেস্টে; ঋণাত্মক রাউন্ডিং)
- [ ] **ইনভয়েস-ভিত্তিক বিলিং:** `GenerateInvoices` (idempotent, `active_item_key`), বিলিং মোড (per_connection/consolidated co-term), আলাদা late fee ইনভয়েস, credit note, void + সংশোধিত ইনভয়েস, write-off ও পরে আদায়, ছাড়, disabled-এ বিল বন্ধ
- [ ] **আয় স্বীকৃতি:** `UNEARNED_REVENUE`, `RecognizeRevenue` জব (হিসাবরক্ষকের sign-off)
- [ ] **কর:** `tax.registration_type` (VAT শুধু নিবন্ধিত tenant-এ), `tax.vat.tax_point`, BIN চালানে, **উৎসে কর কর্তন** (`payment_tax_deductions`, AIT/VDS receivable, সার্টিফিকেট-অপেক্ষমাণ তালিকা), রিসেলার `gross`/`net` উপস্থাপন
- [ ] **Recharge মডেল:** wallet→রিচার্জ (একই transaction), `expires_on`, `validity.*` ও `grace_counts_as_active` (উদাহরণ ৮–১৩, ৯ক), `active_recharge_key`, রসিদ
- [ ] `PaymentService::receive` (lock, idempotency, allocation, `target_connection` ও multi-connection নীতি, journal, সব আর্থিক পোস্টিং এক transaction-এ), reversal, refund, backdate
- [ ] **`money_accounts`** (নম্বর/ড্রয়ার/collector), ম্যানুয়াল পেমেন্ট (কাউন্টার) **teller session ও settlement**, রসিদ (PDF/SMS)
- [ ] **`incoming_payments`, MatchingEngine, unmatched কিউ UI, claim, শেখা alias, TrxID `conflict` কিউ**
- [ ] **SMS-forward:** forwarder Android অ্যাপ (সব প্রদানকারী-SMS, ডেবিটসহ), ডিভাইস নিবন্ধন, parser (bKash/Nagad) ও নমুনা টেস্ট, unparsed কিউ, **ব্যালান্স-চেইন যাচাই**
- [ ] স্টেটমেন্ট CSV reconcile (প্রতি নম্বর), `verified` চিহ্ন, পার্সোনাল নম্বরে স্টেটমেন্ট-অনুস্মারক
- [ ] **SMS সিস্টেম:** gateway abstraction, টেমপ্লেট (বাংলা), outbox, ক্যাটাগরি (otp/transactional/reminder/promo; quiet hours শুধু শেষ দুটিতে), central ক্রেডিট reserve/settle ও রাতের reconcile, OTP রিজার্ভ, dedupe
- [ ] Billing conversion (চলমান সংযোগের type/cycle বদল, প্রিভিউ ও অনুমোদন)
- [ ] Reminder/due/expiry নোটিফিকেশন সময়সূচি
- [ ] বিলিং/পেমেন্ট UI: কাস্টমার ডিটেইলে পেমেন্ট নিন (allocation প্রিভিউ), রিচার্জ, Unmatched, Unverified, ইনভয়েস তালিকা, বকেয়া/মেয়াদ ফিল্টার
- [ ] Day-1 parity ২: Income/Expense/Statement মৌলিক রিপোর্ট (ledger থেকে)
- **Exit:** সব উদাহরণ (10 ডক ১–১৩, ৯ক) টেস্টে অটোমেটেড; property-test (যেকোনো পেমেন্ট/ইভেন্ট ক্রম/পুনরাবৃত্তিতে লেজার সঙ্গতিপূর্ণ, প্রতি কাস্টমারে AR = বকেয়া ইনভয়েস); রাতের consistency জব সবুজ; টাইপো-TrxID ও জাল SMS (চেইন ভাঙা) টেস্ট; হিসাবরক্ষক sign-off (ledger, আয় স্বীকৃতি, VAT tax point)

### Phase 5: Service Automation (৫–৬ সপ্তাহ)
**ডিজাইন:** 12, 10 §৯
- [ ] `connection_holds`, **`ServiceStateResolver` (বিশুদ্ধ)**, `ConnectionStateService::reevaluate`
- [ ] Escalation ladder (`suspend.escalation` একমাত্র উৎস), `EvaluateDue`/`EvaluateExpiry` (১০:০০), reactivation (৩ মোড; আংশিক পেমেন্টে deferral)
- [ ] Promise-to-pay (`deferred_until`), **`suspension_exemptions` ও `service.exempt`**, `notify_only`, pause/resume (`pause.billing`)
- [ ] **নিরাপত্তা বেষ্টনী:** baseline-ভিত্তিক blast-radius ও অনুমোদন, ingestion-health গেট (per-number, ৪৮ ঘণ্টা সীমা ও এসকেলেশন), unmatched-candidate বাদ (সর্বোচ্চ ২ রান), সতর্ক-SMS গার্ড, outage-pause, আগের দিনের preview
- [ ] **Walled garden:** MikroTik restricted profile/pool, allowlist, portal "বিল দিন" পেজ (`restricted/context`: স্বাক্ষরিত টোকেন → সেশন → ID/ফোন + OTP fallback, NAT-এর পেছনেও কাজ করে)
- [ ] **ন্যূনতম Complain/Ticket** (খোলা, অ্যাসাইন, বন্ধ, SMS; SLA পরে P7a-তে): Day-1 parity-র সবচেয়ে ব্যবহৃত মডিউল, পাইলটের আগে দরকার
- [ ] প্যাকেজ বদল: immediate (proration) ও next_cycle (ক্রম: আগে বদল, পরে ইনভয়েস)
- [ ] ম্যানুয়াল hold/unblock, force-sync, reason chips ও "পরে কী ঘটবে" টাইমলাইন UI
- [ ] SMS টেমপ্লেট: pre-restrict, restricted, disabled, reactivated, partial_restore
- **Exit (M1 Internal Alpha):** CHR ল্যাবে সম্পূর্ণ জীবনচক্র; race-টেস্ট (suspend কিউতে থাকতে পেমেন্ট → কাটা হয় না); SaaS read-only-তে পেমেন্ট ও reactivation চলে; শূন্য আনহ্যান্ডলড ব্যর্থতা; 10,000-সংযোগের জব সময় মাপা; বড় tenant-এর বাল্ক কাজের মাঝেও অন্য tenant-এর reactivation p95 < ২ মিনিট

### Phase 6: Reseller, Collector ও Pilot (৫–৭ সপ্তাহ)
**ডিজাইন:** 10 §১১, 13 §৯, 14 §৩.১০, 07
- [ ] **রিসেলার:** hierarchy (`path`), wallet, wholesale ও রেট, চ্যানেল A/B পোস্টিং (`deduct_on = invoice`-এ `RESELLER_WHOLESALE_CLEARING`), `reseller_wallet`/`wholesale_prepaid`/`isp_direct`, credit_limit, কমিশন (একই transaction-এ), low-balance নীতি, top-up অনুমোদন; হিসাব-মডেল ও VAT হিসাবরক্ষকের সিদ্ধান্ত অনুযায়ী (ব্লকার #২৬)
- [ ] **Reseller পোর্টাল** (সাব-ট্রি স্কোপ, `reseller.can_*`)
- [ ] **Collector অ্যাপ:** অফলাইন-first, রুট, ক্যাশ নেওয়া, রসিদ, `collector/sync` (ব্যাচ idempotent), settlement ও নগদ সীমা, ডিভাইস বাঁধা
- [ ] **Technician অ্যাপ (মৌলিক):** টাস্ক, GPS, ছবি, ONU সিরিয়াল
- [ ] Maker-checker UI, role limits UI, access-review রিপোর্ট
- [ ] **Migration cutover:** shadow parity রিপোর্ট UI, billing parity তুলনা, delta sync, **আর্থিক cutover (এক তারিখে পুরো tenant; opening balance শুধু এখানে)**, রাউটার wave ম্যানেজার ও wave-কালের reactivation তালিকা, rollback (reversal-ভিত্তিক), চেকলিস্ট
- [ ] অনবোর্ডিং: demo tenant, বাংলা ভিডিও টিউটোরিয়াল, সাপোর্ট চ্যানেল
- [ ] **পাইলট #১ (greenfield/খুব ছোট ISP):** সরাসরি লাইভ (পূর্বশর্ত: P4-এর হিসাবরক্ষক sign-off), ৩০ দিন stabilization; suspend সময় ও অন্যান্য ডিফল্টের মাপজোখ শুরু (15 ডক §ঘ)
- [ ] **পাইলট #২ (switcher):** shadow (২–৪ সপ্তাহ) → আর্থিক cutover → একটি POP/router দিয়ে নেটওয়ার্ক wave → সব router (wave-কাল ≤ ৭ দিন) → ৩০ দিন stabilization; Pilot parity subset-এর বাইরের মডিউল legacy-তে সমান্তরালে (লিখিত সম্মতি)
- **Exit (M2):** পাইলট #১-এ ৩০ দিন ও পাইলট #২ cutover সম্পন্ন; শূন্য ভুল-কাটা, শূন্য হারানো পেমেন্ট, parity অমিল সম্মত সীমার মধ্যে, rollback ব্যবহার শূন্য বা ব্যাখ্যাত

### Phase 7a: Online Payment, Portal, Support (৬–৮ সপ্তাহ)
**ডিজাইন:** 11, 14 §৪, 01
- [ ] **অনলাইন gateway:** adapter ইন্টারফেস, প্রথম bKash (merchant অনুমোদন সাপেক্ষ), তারপর Nagad, aggregator; `payment_intents`, webhook পাইপলাইন (inbox, retry, DLQ), verify-based প্রক্রিয়া, late-success, refund, chargeback, settlement journal, provider-pull reconcile
- [ ] **Customer Portal/PWA:** OTP, বিল/রসিদ, পেমেন্ট, claim, প্যাকেজ বদল, usage, ticket, রেফারেল
- [ ] **Complain/Ticket পূর্ণ:** SLA, অটো-অ্যাসাইন, technician টাস্ক যোগ; ticket-এর কারণ (reason) বাধ্যতামূলক, zone-ভিত্তিক technician ও তাদের load, ticket বিশ্লেষণ (কোন সময়ে ও কোন এলাকায় বেশি সমস্যা)। বিস্তারিত: [17-task-list.md](17-task-list.md) "ব্যবহারকারী-চাওয়া ফিচার"
- [ ] ড্যাশবোর্ড "আপনার করণীয়" ও রিয়েলটাইম (Reverb)
- [ ] Outage ডিটেক্টর, `MassOutageDetected` → `pause_during_outage`, SMS
- [ ] **কমপ্লায়েন্স:** BTRC সাবস্ক্রাইবার রিপোর্ট (পাইলটের জমা দেওয়া কপির ফরম্যাটে), IP-log অনুসন্ধান ("এই সময়ে এই IP, port কার"; `nat_log_mode`-এর তিন মোড) ও এক্সপোর্ট (step-up, কারণ, `compliance_lookups` audit)
- [ ] রিপোর্ট ও এক্সপোর্ট (async), VAT রিপোর্ট
- **Exit (M3 Beta):** ১০টি ISP পর্যন্ত অনবোর্ড; gateway end-to-end (sandbox → live) পাস; BTRC রিপোর্ট হিসাবরক্ষক/আইনজীবী যাচাই

### Phase 7b: Parity মডিউল (৬–৮ সপ্তাহ)
**ডিজাইন:** 01, 06 §৬
- [ ] Inventory/Stock/assets, সরল Accounting (expenses, salary, period lock), Employee/HR মৌলিক; বেতন শিট, খরচের ক্যাটাগরি, বিনিয়োগ (capex) ম্যাপিং (সিদ্ধান্ত ২০২৬-১২-০৮: 7b-তেই থাকবে)। বিস্তারিত: [17-task-list.md](17-task-list.md) "ব্যবহারকারী-চাওয়া ফিচার"
- [ ] **OLT/ONU:** প্রথমে SNMP read-only (status, Rx/Tx power, offline alert), ১–২ vendor (P0 জরিপে সবচেয়ে প্রচলিত; বাজারে VSOL/BDCOM/C-Data/Huawei প্রত্যেকের ইন্টারফেস আলাদা); ম্যানেজমেন্ট (ONU authorize ইত্যাদি) পরে
- [ ] Network Diagram, Hotspot/voucher (প্রয়োজনে), Discount ওয়ার্কফ্লো, Business Target রিপোর্ট
- [ ] Multi-vendor NAS driver (BDCOM/Huawei) বা FreeRADIUS + CoA (চাহিদা অনুযায়ী ধাপে; RADIUS হলে on-prem/edge বা local fallback বাধ্যতামূলক, 03 ডক fail-open)
- **Exit:** parity checklist (06 ডক §৬) ≥ ৯০%

### Phase 8: Growth ও Intelligence (চলমান, M3-র পর)
- [ ] রেফারেল/loyalty, analytics (ARPU, churn, collection), churn ও দেরির পূর্বাভাস
- [ ] WhatsApp Business/Messenger বট, push
- [ ] Auto service credit (outage-এ ছাড়)
- [ ] Outbound webhooks ও Public API (read-only প্রথমে), ISP-র নিজস্ব ইন্টিগ্রেশন
- [ ] white-label ও custom domain, রিসেলার ব্র্যান্ডিং
- [ ] Partner প্রোগ্রাম (ইন্সটলার/ইঞ্জিনিয়ার)
- [ ] ClickHouse (usage স্কেল প্রয়োজনে)

### Phase 9: Hardening ও GA (৩–৪ সপ্তাহ, তবে অনেক কাজ প্রতি ফেজে সমান্তরাল)
- [ ] **নিরাপত্তা:** স্বাধীন পেন-টেস্ট, tenant isolation আক্রমণ-পরীক্ষা (queue/cache/storage/চ্যানেল সহ), secret/NID নিরীক্ষা, key rotation ড্রিল, VPN concentrator ও রাউটার API user-এর অধিকার নিরীক্ষা, dependency স্ক্যান
- [ ] **লোড:** ১ লাখ+ PPPoE সেশনের ingestion, ১০,০০০ কাস্টমারের রাতের জব, বড় তালিকা ও সার্চ লেটেন্সি, queue ব্যাকলগ নিষ্কাশন
- [ ] **বিলিং/পেমেন্ট regression** পূর্ণ স্যুট, ১২ মাসের সিমুলেশন
- [ ] **Failure drill:** রাউটার ডাউন, VPN concentrator ডাউন, Redis ডাউন, DB failover, provider ডাউন, SMS gateway ডাউন (সব ক্ষেত্রে fail-open প্রমাণ: কোনো লাইন কাটে না)
- [ ] **Backup/restore ড্রিল** (per-tenant PITR), disaster recovery রানবুক
- [ ] মনিটরিং/অ্যালার্ট রানবুক (dead webhooks, ReactivationFailed, ingestion অস্বাস্থ্য ইত্যাদি)
- [ ] সাপোর্ট প্রক্রিয়া, SLA, status page, ঘটনা-প্রতিক্রিয়া পরিকল্পনা
- [ ] আইনি/নীতি: ব্যবহারশর্ত, ডেটা সুরক্ষা নীতি, কর্মী অ্যাক্সেস নীতি
- [ ] প্রাইসিং ও বিলিং (SaaS) চূড়ান্ত
- **Exit (M4 GA):** গেট তালিকা (§৫) সব সবুজ

## ৪. সিদ্ধান্ত-ব্লকার (কোন ফেজের আগে কী জানা দরকার)
| # | সিদ্ধান্ত | ডক | দরকার | বর্তমান ঝোঁক |
|---|---|---|---|---|
| 1 | টার্গেট ISP আকার, প্রথম NAS (শুধু MikroTik?) | 00 | P0 | ছোট–মাঝারি, MikroTik প্রথম |
| 2 | Admin UI প্রযুক্তি | 14, ADR-0001 | P1 শুরু | **নির্ধারিত:** Inertia + Vue 3 (+ Tailwind, Vite) |
| 3 | Tenancy: লাইব্রেরি বনাম নিজস্ব | 03, ADR-0002 | P1 শুরু | **নির্ধারিত:** নিজস্ব লেয়ার (database-per-tenant) |
| 4 | মোবাইল: Flutter বনাম PWA | 14 | P2 (ডিজাইন), P6 (বিল্ড) | খোলা |
| 5 | VAT/ইনভয়েস ফরম্যাট, হিসাবরক্ষক sign-off | 10, 15 §ক.৩ | P4 শুরুর আগে | brief প্রস্তুত; প্রস্তাব: VAT শুধু নিবন্ধিত tenant-এ, হার tenant বসাবে; sign-off বাকি |
| 6 | রিসেলার ledger পোস্টিং sign-off | 10, 15 §ক.৪ | P6 শুরুর আগে | brief প্রস্তুত (#২৬-এর সাথে); sign-off বাকি |
| 7 | মার্চেন্ট অ্যাকাউন্ট মডেল (ISP-র নিজস্ব বনাম প্ল্যাটফর্ম) | 11 | P0 (আবেদন), P7a | ISP-র নিজস্ব সুপারিশ |
| 8 | SMS forwarder বিতরণ | 11 | P4 | বাকি |
| 9 | Walled garden: সব ISP-র জন্য নাকি সরাসরি disable | 12 | P5 | খোলা |
| 10 | Ladder ডিফল্ট ও blast-radius % | 12 | P5 | restricted→৭ দিন→disabled, ১০% |
| 11 | `suspend.scope` (connection/customer), terminate স্বয়ংক্রিয় কি | 12 | P5 | connection; terminate মানুষ |
| 12 | Usage ডেটা: MySQL-এ শুরু, ClickHouse পরে | 08 | P3 | নির্ধারিত |
| 13 | সরল মোড (এক-ব্যক্তি ISP) ও maker-checker ডিফল্ট | 13 | P2 | **নির্ধারিত:** দ্বিতীয় approver না থাকলে owner self-approve (step-up, কারণ, audit, সারাংশ); maker-checker সীমা-ভিত্তিক |
| 14 | PPPoE পাসওয়ার্ড দৃশ্যমানতা | 13 | P2 | ডিফল্ট শুধু reset |
| 15 | প্রথম gateway | 11 | P7a | bKash, মার্চেন্ট অনুমোদন সাপেক্ষ |
| 16 | Legacy সফটওয়্যারের এক্সপোর্ট ফরম্যাট ও রাউটার স্ক্রিপ্ট আচরণ | 07 | P2 | নমুনা সংগ্রহ বাকি |
| 17 | প্রাইসিং মডেল | 04, 06 | P6 (পাইলট শেষে) | active customer ভিত্তিক |
| 18 | **রাউটার-সংযোগ মডেল** (VPN বনাম পাবলিক API-SSL), RouterOS v6/v7 সমর্থন | 03, 15 §গ.১ | P0 (P3-এর আগে বাধ্যতামূলক) | VPN ডিফল্ট (v7: WireGuard, v6: SSTP); জরিপ-ফর্ম প্রস্তুত; বন্ধ হবে ≥৮০% রাউটারে VPN সম্ভব হলে |
| 19 | Recharge-এ "active"-এর সংজ্ঞা (grace/promise গণ্য) | 10 §২০.৪ | P4 | **নির্ধারিত:** লাইন চালু থাকলেই active (`grace_counts_as_active`); কাটার পরে পেমেন্টে চালু-থাকা lapse দিন বাদ (`charge_served_lapse_days`) |
| 20 | আয় স্বীকৃতি (`UNEARNED_REVENUE`) ও VAT tax point | 10 §৮.১, 15 §ক.২–ক.৩ | P4 (হিসাবরক্ষক) | `service_period`; `tax.vat.tax_point = invoice` (অগ্রিমেই VAT হলে কাঠামো বদলায়); sign-off বাকি |
| 21 | আর্থিক cutover পুরো tenant এক তারিখে, রাউটার শুধু wave-এ | 07 | P2 (migration ডিজাইন) | **নির্ধারিত** |
| 22 | SaaS read-only-তে টাকা-প্রবেশ ও reactivation সবসময় খোলা | 09 §৩ | P1 | **নির্ধারিত (লক)** |
| 23 | IP-log retention ও BTRC রিপোর্ট | 08, 09, 15 §খ.১–খ.২ | P0 (আইনি), P3/P7a (বাস্তবায়ন) | প্রস্তাব ৩৬৫ দিন (১৮০ live + ১৮০ আর্কাইভ; BTRC-র ৩ মাসের নিয়ম ও ৬+৬ মাসের খসড়া দুটোই ঢাকে); BTRC ফরম্যাট পাইলটের কপি থেকে; আইনি sign-off বাকি |
| 24 | পাইলট বিন্যাস (#১ greenfield, #২ switcher) ও Pilot parity subset | 02 §১.২, 15 §গ.২ | P0 | greenfield আগে; parity তালিকা-ফর্ম প্রস্তুত, পাইলটের সই বাকি |
| 25 | Billing type/cycle রূপান্তর নীতি | 10 §২১ | P4 | **নির্ধারিত:** setting শুধু নতুনের ডিফল্ট, চলমানে স্পষ্ট conversion |
| 26 | রিসেলার হিসাব-মডেল (একই ledger বনাম রিসেলার sub-ledger) ও VAT ইনভয়েস কে দেবে | 10 §১১, 15 §ক.৪ | P4 (হিসাবরক্ষক; #৬-এর সাথে) | প্রস্তাব: এজেন্ট-রিসেলারে ISP principal, gross আয়, ISP-র BIN-এ চালান; লাইসেন্সধারী sub-ISP আলাদা tenant (sub-ledger ফিচার নয়); sign-off বাকি |
| 27 | suspend জবের সময় | 09, 12, 15 §ঘ | P5 | ১০:০০ (অফিস সময়); P0-তে legacy পেমেন্টের সময়-বিশ্লেষণ, P6-এ shadow → live মাপ; নিয়ম: সেদিনই টাকা দিয়ে ফেরা ≤২০% হলে ১০:০০ থাকবে |
| 28 | **উৎসে কর কর্তন (AIT/VDS)** সহ কর্পোরেট পেমেন্ট | 10 §৭, 15 §ক.৫ | P4 (হিসাবরক্ষক) | কর্তন লাইন + receivable + সার্টিফিকেট ট্র্যাকিং; হার ও পোস্টিং sign-off বাকি |
| 29 | **NAT/CGNAT-এর পেছনের কাস্টমার শনাক্ত** (IP-log-এর অংশ) | 08, 09, 15 §খ.৩ | P3 (ল্যাব), P7a (অনুসন্ধান) | `nat_log_mode`: deterministic ম্যাপিং প্রস্তাবিত, নয়তো ISP-র নিজের syslog; আইনি নিশ্চিতকরণ বাকি |

## ৫. Definition of Done (প্রতি ফেজ ও প্রতি ফিচার)
1. **টেস্ট:** unit + feature; আর্থিক/suspension/payment-এ **property-based** টেস্ট; ম্যাট্রিক্স-চালিত permission টেস্ট; tenant isolation টেস্ট সবুজ।
2. **Idempotency ও outbox** প্রমাণিত (ক্র্যাশ ও পুনরাবৃত্তি টেস্ট)।
3. **Audit ও correlation_id** চালু; সংবেদনশীল ডেটা লগে নেই।
4. **কনফিগারযোগ্য নিয়ম hardcode নয়** (`SettingsResolver`/Policy DTO) ও প্রতিটি মানের টেস্ট।
5. **OpenAPI ও event schema** হালনাগাদ, contract diff CI-তে।
6. **UI:** বাংলা+ইংরেজি, মোবাইল ভিউ, অ্যাক্সেসযোগ্য, খালি/ত্রুটি অবস্থা; ব্যবহার-বান্ধবতার ১২ নিয়ম মানা ([05 ডক §৩.৯](05-ui-design.md)); ফেজের task test-এর লক্ষ্য পূরণ (05 ডক §৭: P2, P4, P5, P6-এর Exit-এর অংশ)।
7. **Observability:** মেট্রিক ও অ্যালার্ট; রানবুকে এন্ট্রি।
8. **ডক হালনাগাদ** (এই ডিজাইন ডক বদলালে একই PR-এ)।
9. **Migration স্ক্রিপ্ট** backward-compatible (expand→migrate→contract)।
10. **Seed/প্রিসেট** হালনাগাদ।

### GA গেট (M4)
| গেট | শর্ত |
|---|---|
| নিরাপত্তা | স্বাধীন পেন-টেস্টে কোনো Critical/High খোলা নয় |
| Isolation | cross-tenant অ্যাক্সেস শূন্য (স্বয়ংক্রিয় + পেন-টেস্ট) |
| আর্থিক | ১২ মাসের সিমুলেশনে ledger অমিল শূন্য; রাতের চেক ৩০ দিন সবুজ |
| ভুল-কাটা | পাইলট ও বেটায় ভুল-কাটা শূন্য (বা প্রতিটির মূল কারণ ঠিক); failure drill-এ fail-open প্রমাণিত |
| কমপ্লায়েন্স | IP-log retention আইনি সীমায়, BTRC রিপোর্ট যাচাইকৃত |
| হারানো পেমেন্ট | শূন্য; `dead` webhook ব্যাকলগ শূন্য |
| Backup | per-tenant restore ড্রিল সফল, RPO/RTO নির্ধারিত ও পরিমাপিত |
| লোড | লক্ষ্য কাস্টমার/সেশনে সময়-সীমা পূরণ |
| Parity | 06 ডক §৬ তালিকা ১০০% |
| সাপোর্ট | বাংলা সাপোর্ট, SLA, status page চালু |
| আইনি | ব্যবহারশর্ত, ডেটা নীতি, VAT sign-off |

## ৬. প্রকৌশল প্রক্রিয়া
- **Modular monolith** (এক Laravel অ্যাপ, ডোমেইন-ভিত্তিক মডিউল); microservice নয় (শুরুতে জটিলতা বাড়ায়)। শুধু FreeRADIUS/ClickHouse-এর মতো স্বতন্ত্র উপাদান আলাদা।
- **Branching:** trunk-based, ছোট PR, feature flag দিয়ে অসমাপ্ত কাজ লুকানো (`feature_flags`)।
- **পরিবেশ:** local → CI → staging (CHR রাউটার + fake gateway/SMS) → production।
- **টেস্ট সিমুলেটর:** `FakeDriver`, `FakeGateway`, `FakeSmsDevice` (CI-তে), এবং ল্যাবে RouterOS CHR।
- **CI:** Pint, PHPStan (সর্বোচ্চ স্তর ধীরে ধীরে), Pest, OpenAPI diff, event schema টেস্ট, migration dry-run, tenant isolation স্যুট।
- **Code review:** আর্থিক/suspension/permission কোডে দুই-জন রিভিউ।
- **রিলিজ:** ব্লু-গ্রিন বা রোলিং; tenant migration batched; কোনো আর্থিক পরিবর্তন শুক্রবার/মাসের শুরুতে নয়।
- **ADR (সিদ্ধান্ত-রেকর্ড):** `docs/adr/` — প্রতিটি বড় প্রযুক্তি-সিদ্ধান্ত একটি ছোট নোট।

## ৭. MVP ছোট করার বিকল্প (সময় চাপে)
M2 (পাইলট) পর্যন্ত যা সত্যিই দরকার তার ন্যূনতম:
| বাদ/পিছানো যায় | যুক্তি |
|---|---|
| Technician অ্যাপ (web টাস্ক যথেষ্ট) | পাইলটে স্টাফ মোবাইল-web দিয়ে চলে |
| Collector অ্যাপের পূর্ণ অফলাইন → PWA-তে প্রথমে | Flutter পরে |
| Walled garden → শুধু disable (ঐচ্ছিক ধাপ) | কিছু ISP-র জন্য যথেষ্ট |
| Sub-reseller (গভীরতা ১ লেভেল) | বহুস্তর পরে |
| `isp_direct`/`wholesale_prepaid` মোড | `reseller_wallet` প্রথমে |
| Consolidated billing মোড | `per_connection` প্রথমে |
| late fee, promise ছাড়া অন্যান্য ছাড় | |
**বাদ দেওয়া যাবে না:** ledger কর্নেল, idempotency/outbox, permission ও audit, SMS-forward ম্যাচিং ও ব্যালান্স-চেইন, holds/resolver ও নিরাপত্তা বেষ্টনী, shadow mode (সব side-effect সহ), রাউটার-সংযোগ (VPN) ও minimal-privilege API user, reconcile-এর বাহ্যিক-পরিবর্তন রিপোর্ট, বাংলা UI।
> পাইলট #২ (switcher) সময়ের চাপে পিছিয়ে দেওয়া যায় (M2 পাইলট #১ দিয়ে), কিন্তু shadow mode বাদ দিয়ে switcher-এ cutover নয়।

## ৮. ঝুঁকি-রেজিস্টার (roadmap-সম্পর্কিত)
| ঝুঁকি | প্রভাব | প্রশমন |
|---|---|---|
| Scope ফুলে যাওয়া | দেরি | MVP কাট-অফ ও ফেজ-gate; "parity" গেট GA-তে, MVP-তে নয় |
| Merchant অনুমোদনে দেরি | অনলাইন পেমেন্ট আটকা | P0-তে আবেদন; SMS-forward আগে |
| পাইলট ISP না পাওয়া | যাচাই বিলম্ব | P0-তে ২–৩ বিকল্প, ফ্রি অনবোর্ডিং; greenfield পাইলট সহজে পাওয়া যায় |
| ledger ভুল | আর্থিক ক্ষতি/বিশ্বাস | property-test, হিসাবরক্ষক sign-off, রাতের চেক |
| ভুল-কাটা | সুনাম | নিরাপত্তা বেষ্টনী, shadow parity, ধাপে cutover |
| Legacy ফরম্যাট অচেনা | migration ব্যর্থ | adapter plugin, generic CSV, নমুনা আগেই |
| দলের গতি অনুমানের চেয়ে কম | সময়সূচি | P2 শেষে পুনর্মূল্যায়ন; ফিচার কাটা |
| একক-ব্যক্তি নির্ভরতা (bus factor) | ঝুঁকি | ADR, ডক, কোড রিভিউ |
| নিয়ম পরিবর্তন (VAT/BTRC) | বিলিং ভুল | সব কনফিগারযোগ্য, effective-dated |
| রাউটারে পৌঁছানো যায় না (পাবলিক IP নেই, পোর্ট বন্ধ) | P3/পাইলট আটকে যায় | VPN ডিফল্ট, P0 জরিপ, tunnel script |
| প্ল্যাটফর্ম হ্যাক = শত ISP-র রাউটার নিয়ন্ত্রণ | বিপর্যয় | minimal-privilege API user, VPN, per-tenant key, পেন-টেস্টে আলাদা নজর |
| পার্সোনাল bKash/Nagad নম্বর ব্যবসায় ব্যবহারে প্রদানকারীর আপত্তি/সীমা | পথ B অস্থির | merchant/agent নম্বরে উৎসাহ, gateway P7a-তে, statement/চেইন যাচাই |
| মোবাইল সক্ষমতা নেই (forwarder native লাগে) | P4/P6 দেরি | P3 থেকে Android/Flutter ডেভেলপার, নয়তো forwarder ছাড়া সব PWA |
| Pilot-এ Day-1 parity ঘাটতি | পাইলট ISP ফিরে যায় | Pilot parity subset (P0), P5-এ ন্যূনতম Complain, বাকি legacy-তে সমান্তরালে |
| Recharge/billing নিয়মে নীরব revenue leak | আয় কমে, ধরা পড়ে দেরিতে | grace/promise-এ "active", রাতের consistency, পাইলটে মাসিক আয় তুলনা |

## ৯. দ্রুত তালিকা: কোন ফেজ কোন ডিজাইন ডক
| Phase | ডক |
|---|---|
| P0 | 01, 04, 06, 15 |
| P1 | 03, 08, 09, 13, 14, 16, ADR-0001–0004 |
| P2 | 05, 07, 08, 09 |
| P3 | 03, 07, 12 |
| P4 | 10, 11 |
| P5 | 12, 10 |
| P6 | 10, 13, 14, 07 |
| P7a | 11, 14, 01 |
| P7b | 01, 06 |
| P8 | 06, 14 |
| P9 | সব |

## ১০. সময়ের মোটামুটি যোগফল (অনুমান)
| ফেজ | সপ্তাহ | ক্রমবর্ধমান |
|---|---|---|
| P0 (সমান্তরাল) | ২–৪ | — |
| P1 | ৪–৬ | ৪–৬ |
| P2 | ৪–৬ | ৮–১২ |
| P3 (+ রাউটার-সংযোগ) | ৫–৭ | ১৩–১৯ |
| P4 | ৬–৮ | ১৯–২৭ |
| P5 (+ ন্যূনতম Complain) | ৫–৬ | ২৪–৩৩ → **M1** |
| P6 | ৫–৭ | ২৯–৪০ → **M2 (পাইলট)** |
| P7a | ৬–৮ | ৩৫–৪৮ → **M3** |
| P7b | ৬–৮ | ৪১–৫৬ |
| P9 | ৩–৪ | ৪৪–৬০ → **M4 (GA)** |
অনুমান: ২–৩ backend ডেভেলপার + ১ UI ডিজাইনার **+ P3 থেকে ১ জন মোবাইল ডেভেলপার**। P3 ও P2-র কিছু অংশ, P4-র UI ও backend সমান্তরালে চলতে পারে; ওপরের ক্রমবর্ধমান সংখ্যা ধারাবাহিক ধরে। অর্থাৎ পাইলট ~৭–৯.৫ মাস, GA ~১০–১৪ মাস, বড় অনিশ্চয়তা সহ (আগের অনুমান P7-এর পরিধি ও রাউটার-সংযোগ কাজ কম ধরেছিল)। প্রথম দুই ফেজের বাস্তব গতি দেখে এই সংখ্যা সংশোধন করুন।
