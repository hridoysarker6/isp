# আর্কিটেকচার

## স্তর
Request (validation) -> Controller (thin) -> Service (business logic, transaction) -> Repository (query)

## Tenancy
- **নিজস্ব লেয়ার** (লাইব্রেরি নয়), শুধু database-per-tenant। উপাদান (`TenantContext`, হোস্ট-ভিত্তিক নির্ণয়, queue payload-এ tenant, cache prefix, tenant disk, চ্যানেল নাম, scheduler fan-out, encryption key) ও টেস্ট: [ADR-0002](adr/0002-own-tenancy-layer.md)।
- Context ছাড়া `tenant` connection-এ query হলে exception (fail closed), চুপচাপ অন্য DB নয়।
- Central DB: tenants, domains, SaaS plans/subscriptions, রাউটার VPN address plan (`router_tunnels`)।
- প্রতি ISP-র আলাদা DB। Migration runner batched ও queued; একজন ব্যর্থ হলে বাকিরা আটকাবে না।
- **Isolation টেস্ট শুধু HTTP-তে নয়।** CI-তে স্বয়ংক্রিয়ভাবে:
  - API: tenant A-র টোকেন দিয়ে tenant B-র ডেটা চাওয়া ব্যর্থ।
  - Queue: job ভুল tenant connection-এ model পুনরুদ্ধার করে না (SerializesModels, tenant context job-এর সাথে যায়)।
  - Cache/lock: Redis key-তে সবসময় tenant prefix।
  - Storage: file path tenant-বদ্ধ; অন্য tenant-এর path অনুমানে অ্যাক্সেস নেই।
  - Realtime: Reverb চ্যানেল অনুমোদন tenant-বদ্ধ।
  - Scheduled command: প্রতিটি tenant-এর জন্য আলাদা context, কোনো ক্রস-tenant query নয়।
  - Octane (চালু হলে): একটি অনুরোধের static/singleton state পরের অন্য-tenant অনুরোধে থাকে না।

## Router connectivity (রাউটারে পৌঁছানোর পথ)
সমস্যা: SaaS ক্লাউডে, রাউটার ISP-র অফিসে। অনেক রাউটারের পাবলিক IP নেই বা ডায়নামিক; API পোর্ট (8728/8729) ইন্টারনেটে খোলা রাখা বড় আক্রমণ-পৃষ্ঠ। আর আমাদের প্ল্যাটফর্মের হাতে শত ISP-র রাউটারের write-access থাকবে, তাই প্ল্যাটফর্ম হ্যাক মানে বিশাল blast radius।
- **ডিফল্ট: VPN।** রাউটার আমাদের concentrator-এ dial-out করে (RouterOS v7-এ WireGuard; v6-এ SSTP/OVPN)। প্রতি রাউটারের আলাদা peer ও কী (`router_tunnels`, central)। আমরা শুধু tunnel IP দিয়ে API-তে যাই।
- **Address plan:** ISP-দের প্রাইভেট সাবনেট overlap করে, তাই tunnel IP platform-ব্যাপী বরাদ্দ (central-এ unique); tenant-এর LAN-এ রাউট নয়, শুধু রাউটারের API।
- **বিকল্প: `public_api`।** শুধু API-SSL, আর রাউটারের firewall-এ কেবল আমাদের স্থির egress IP allow। প্লেইন API (8728) কখনো নয়।
- **Minimal-privilege API user:** আলাদা RouterOS group, শুধু দরকারি অধিকার (ppp secret/active, queue, ip pool, address-list, read); `policy`, `password`, ssh/winbox/ftp নয়। credential প্রতি রাউটারে আলাদা, rotate সম্ভব।
- অনবোর্ডিং: `/routers/{id}/tunnel` RouterOS script দেয় (peer, firewall, API user); health-এ tunnel অবস্থা।
- P0-তে যাচাই: পাইলট ISP-দের RouterOS সংস্করণ, পাবলিক IP, VPN বসানোর সম্মতি।

## Network layer
```
Service -> NetworkCommand (DB) -> Queue job -> NetworkDriver -> (VPN tunnel) -> Router
```
- Business logic সরাসরি MikroTik API ডাকে না।
- Driver: MikroTik (প্রথম), পরে RADIUS CoA, BDCOM, Huawei।
- Per-router Redis lock, concurrency limit, retry/backoff, circuit breaker।
- Desired state DB-তে; reconciliation job drift ঠিক করে, আর বাহ্যিক হাতে-করা পরিবর্তন ও অচেনা secret owner-কে রিপোর্ট করে (12 ডক §৫.৫)।
- PPPoE username tenant-wide unique, যাতে পরে RADIUS-এ সরানো যায়।

## Fail-open নীতি (লক করা)
প্ল্যাটফর্ম, queue, DB বা রাউটার-tunnel ডাউন থাকলে **কোনো লাইন কাটা হয় না**: নতুন suspend থামে, রাউটার যেমন আছে তেমন চলে; ফিরে এলে আগে reactivation।
- **RADIUS পর্যায়ে সতর্কতা:** RADIUS ক্লাউডে বসালে আমাদের আউটেজ মানে সব ISP-র নতুন PPPoE লগইন বন্ধ (fail-closed)। তাই RADIUS ডিজাইনে on-prem/edge RADIUS বা NAS-এ local fallback বাধ্যতামূলক; এই নীতি না মানলে RADIUS চালু নয়।

## Ledger ও পেমেন্ট
- Append-only double-entry ledger। Balance = entry-র যোগফল।
- **সব আর্থিক পোস্টিং মূল transaction-এ** (allocation, wallet auto-apply, auto-recharge, wholesale, কমিশন); event consumer কখনো journal লেখে না।
- Payment webhook: raw payload সংরক্ষণ -> signature যাচাই -> idempotency (TrxID) -> allocation (transaction)।
- Allocation নীতি configurable: oldest invoice first, নির্দিষ্ট invoice, wallet-এ advance; একাধিক সংযোগে `target_connection` বা multi-connection ক্রম।
- টাকা কোথায় আছে: প্রতি bKash/Nagad নম্বর, ক্যাশ ড্রয়ার, collector আলাদা `money_accounts`।
- Reseller wallet একই ledger মডেলে।

## Scheduled jobs (সব idempotent)
- Invoice generation, আয় স্বীকৃতি, due reminder, suspension, reactivation, reconciliation, SaaS subscription check।
- প্রতিটি job run-key (tenant + job + period) দিয়ে ডুপ্লিকেট আটকায়।
- সব tenant একই মিনিটে শুরু করে না: tenant-ভেদে নির্ধারিত jitter।

## Queue ও multi-tenant fairness
- Queue আলাদা: billing, payments, network-high (reactivation), network-normal, network-low, sms, migration, reports, default।
- প্রতি tenant-এ concurrency সীমা, যাতে একটি বড় tenant-এর ১০ হাজার ইনভয়েস বা বাল্ক SMS অন্যদের আটকায় না। এটা অ্যাপের ভেতরে job middleware (Redis funnel, key `t:{uuid}:q:{queue}`), Horizon-এর ওপর নির্ভর নয় (ADR-0002 #৫)।
- `network-high`-এর আলাদা worker pool, যা কখনো বাল্ক কাজে ব্যস্ত হয় না।
- SLO: "পেমেন্ট থেকে লাইন চালু p95 < ২ মিনিট", মেট্রিক ও অ্যালার্টসহ।

## ডেটা
- Usage aggregate ও `session_history` শুরুতে tenant MySQL-এ (মাসিক partition), repository ইন্টারফেসের আড়ালে; বড় হলে ClickHouse (সিদ্ধান্ত: 08 ডক §৮)।
- `session_history` (IP ↔ user ↔ সময়) কমপ্লায়েন্সের জন্য বন্ধ করা যায় না; retention আইনি সীমা অনুযায়ী (platform-লক)।
- NID ছবি এনক্রিপ্টেড object storage-এ।
- সময়ের কলাম `DATETIME` (UTC), `TIMESTAMP` নয়।

## Real-time
- Laravel Reverb: live online-user ও alert।

## নিরাপত্তা
- Admin 2FA, IP allowlist, rate limit, audit log।
- **Envelope encryption:** প্রতি tenant-এর আলাদা data key (central-এ master key দিয়ে মোড়ানো; master key KMS/আলাদা সার্ভারে)। router/gateway/SMS secret ও NID সেই key-তে। এক key ফাঁস মানে সব tenant নয়। Key rotation রানবুক বাধ্যতামূলক।
- Impersonation কেবল super-admin, সম্পূর্ণ লগসহ।
- Audit ও journal-এ hash-chain (প্রস্তাবিত, tamper-evidence)।

## Performance
- শুরুতে **PHP-FPM**; Octane শুধু তখন, যখন isolation স্যুট Octane-এর নিচে সবুজ (state leak ঝুঁকি)।
- Redis cache, cursor pagination; Horizon দিয়ে queue মনিটরিং (শুধু Linux-এ: CI, staging, production; লোকাল Windows-এ `queue:work`, [ADR-0003](adr/0003-dev-environment.md))।

## Admin UI
- Laravel + Inertia + Vue 3 + Tailwind ([ADR-0001](adr/0001-admin-ui-inertia-vue.md))। Inertia controller ও API controller দুটোই thin, একই Service ডাকে; page prop-এ সংবেদনশীল ক্ষেত্র নয়।

## টেস্ট কৌশল
- Unit: billing/proration/allocation (ঋণাত্মক রাউন্ডিং সহ)।
- Feature: payment webhook, suspension lifecycle।
- Fake NetworkDriver দিয়ে router failure ও tunnel ডাউন সিমুলেশন।
- Tenant isolation (উপরের সব পথ) ও permission matrix টেস্ট।
- আর্কিটেকচার টেস্ট: কোনো event consumer `LedgerService` ডাকে না।
