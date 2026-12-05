# Payment ও Webhook ফ্লো

সম্পর্কিত: [10-billing-engine.md](10-billing-engine.md) (পেমেন্ট প্রয়োগ), [08-db-schema.md](08-db-schema.md), [09-configuration.md](09-configuration.md)
> **সতর্কতা:** bKash, Nagad, SSLCommerz, aamarPay ইত্যাদির API ও callback আচরণ এখানে সাধারণ কাঠামোয় বর্ণিত। বাস্তবায়নের আগে প্রতিটি প্রদানকারীর সর্বশেষ ডকুমেন্টেশন ও মার্চেন্ট চুক্তি দেখে প্রতি adapter যাচাই করুন। এই ডক সেই adapter-এর **চুক্তি (contract)** ঠিক করে।

## ১. তিনটি ইনপুট পথ
| পথ | কে টাকা পায় | কীভাবে সিস্টেমে আসে | নির্ভরযোগ্যতা |
|---|---|---|---|
| **A. অনলাইন চেকআউট** (portal/app/payment link) | ISP-র মার্চেন্ট অ্যাকাউন্ট | gateway callback + server-to-server verify | সর্বোচ্চ |
| **B. মার্চেন্ট/এজেন্ট/পার্সোনাল নম্বরে পেমেন্ট** | ISP-র bKash/Nagad নম্বর | SMS-forward অ্যাপ, বা স্টেটমেন্ট CSV/API | মাঝারি (যাচাই দরকার) |
| **C. ম্যানুয়াল** (কাউন্টার, collector, রিসেলার, স্টাফ) | স্টাফ/collector | UI/অ্যাপ থেকে সরাসরি | স্টাফ-নির্ভর (audit সহ) |

তিন পথই শেষে **একই `PaymentService::receive()`**-এ মেশে (দেখুন 10 ডক ৭ নম্বর)। এতে allocation, ledger, reactivation এক জায়গায়।

## ২. মূল নীতি
1. **কখনো ক্লায়েন্ট/ব্রাউজারকে বিশ্বাস নয়।** সাফল্য মানে provider-এর server-to-server verify।
2. **Raw আগে সংরক্ষণ, প্রসেস পরে।** প্রতিটি webhook/SMS/callback হুবহু সংরক্ষিত।
3. **Exactly-once প্রভাব:** একই ঘটনা কতবার এলেও লেজারে একবারই। কী = `{provider}:{trx_id}`।
4. **টাকা এলে হারাবে না:** প্রত্যাশা মেলে না (intent মেয়াদ শেষ, অন্য amount, অজানা কাস্টমার) তবুও গ্রহণ করে "unmatched/ফ্ল্যাগড" কিউতে; কখনো ফেলে দেওয়া নয়।
5. **Amount ও গন্তব্য সার্ভারে ঠিক হয়,** ক্লায়েন্ট থেকে নয়।
6. **দ্রুত ack:** webhook-এ ২০০ দ্রুত ফেরত, কাজ queue-তে।
7. **আর্থিক ঘটনা ও নেটওয়ার্ক ঘটনা আলাদা:** পেমেন্ট সফল হলে ledger আগে (transaction), reactivation পরে (outbox)।
8. **Test বনাম live কঠোরভাবে আলাদা;** test পেমেন্ট ledger-এ যায় না।

## ৩. কম্পোনেন্ট
```
Gateway Adapters (bKash, Nagad, SSLCommerz, aamarPay… একই ইন্টারফেস)
Central Webhook Receiver  -> gateway_webhook_inbox
Tenant Router             -> কোন tenant
PaymentIntentService      -> চেকআউট শুরু/শেষ
SmsIngestService          -> forwarder থেকে SMS, parser
MatchingEngine            -> incoming_payments -> customer
ClaimService              -> কাস্টমারের "আমি পেমেন্ট করেছি"
PaymentService (10 ডক)    -> receive / reverse / refund
ReconciliationService     -> provider রিপোর্ট বনাম আমাদের রেকর্ড
```
### Adapter ইন্টারফেস
```php
interface PaymentGatewayAdapter {
    public function code(): string;                          // bkash, nagad, sslcommerz ...
    public function createPayment(PaymentIntent $i): CreateResult; // redirect_url, provider_ref
    public function verify(string $providerRef): VerifiedPayment;  // server-to-server সত্য
    public function parseWebhook(Request $r): ?WebhookEvent;       // signature যাচাই সহ
    public function refund(Payment $p, int $amountMinor): RefundResult;
    public function fetchReport(DateRange $r): iterable;           // reconcile (সমর্থিত হলে)
}
```
`VerifiedPayment`: provider_trx_id, amount_minor, currency, status, payer_msisdn?, paid_at, merchant_ref।

## ৪. মার্চেন্ট অ্যাকাউন্টের মালিকানা (ব্যবসায়িক ও আইনি সিদ্ধান্ত)
| মডেল | টাকা কার কাছে | সুবিধা | ঝুঁকি |
|---|---|---|---|
| **১. ISP-র নিজস্ব মার্চেন্ট** (প্রস্তাবিত শুরুতে) | সরাসরি ISP | আমরা টাকা ধরি না; আইনি ঝুঁকি কম | প্রতি ISP-কে মার্চেন্ট আবেদন করতে হয়; অনবোর্ডিং ধীর |
| **২. প্ল্যাটফর্মের একত্র অ্যাকাউন্ট** | আমাদের হাতে, পরে ISP-কে settlement | সহজ অনবোর্ডিং, একক আবেদন | টাকা ধরলে payment aggregator/PSP নিয়ম ও লাইসেন্স প্রশ্ন; ঝুঁকি ও দায় অনেক |
> মডেল ২ চালুর আগে আইনজীবী ও ব্যাংক/মোবাইল ওয়ালেট প্রদানকারীর সাথে নিশ্চিত হোন। ডিজাইন দুই মডেলই সমর্থন করে: `gateway_accounts.owner = tenant | platform`, আর ledger-এ platform মডেলে অতিরিক্ত `GATEWAY_PAYABLE_TO_TENANT` অ্যাকাউন্ট লাগবে (বাস্তবায়নের সময় যোগ)।

## ৫. পথ A: অনলাইন চেকআউট
### ৫.১ State: `payment_intents`
```mermaid
stateDiagram-v2
  [*] --> created
  created --> redirected : provider createPayment ঠিক
  created --> failed : create ব্যর্থ
  redirected --> pending : callback/ফেরত
  redirected --> expired : TTL শেষ
  pending --> succeeded : verify সফল ও amount মেলে
  pending --> failed : verify ব্যর্থ/বাতিল
  pending --> needs_review : amount/মার্চেন্ট অমিল
  expired --> succeeded : পরে টাকা এসেছে (late success)
  succeeded --> refunded
```
### ৫.২ ক্রম
```mermaid
sequenceDiagram
  participant C as কাস্টমার (portal)
  participant A as আমাদের সার্ভার
  participant P as Provider (bKash/Nagad…)
  participant Q as Queue
  C->>A: "এখনই পরিশোধ" (purpose, amount সার্ভার নির্ধারিত)
  A->>A: PaymentIntent তৈরি (idempotency_key, TTL)
  A->>P: createPayment(amount, merchant_ref=intent_uuid, callback_url)
  P-->>A: provider_ref, redirect_url
  A-->>C: redirect
  C->>P: পেমেন্ট সম্পন্ন (PIN/OTP)
  P-->>C: callback URL-এ ফেরত (status শুধু ইঙ্গিত)
  C->>A: callback (ব্রাউজার)
  P-->>A: webhook/IPN (আসতেও পারে নাও পারে)
  A->>A: inbox-এ raw সংরক্ষণ (event_id unique)
  A->>Q: ProcessPaymentEvent(intent)
  Q->>P: verify(provider_ref)   // সত্যের উৎস
  P-->>Q: VerifiedPayment
  Q->>A: PaymentService::receive(idempotency "provider:trx_id")
  A-->>C: সফল/ব্যর্থ/"যাচাই হচ্ছে" পেজ
```
### ৫.৩ নিয়ম
- `merchant_ref` = intent UUID; ফেরত আসা ঘটনা এটা দিয়ে intent খোঁজে।
- Verify-তে মিলাতে হয়: amount = intent amount, currency = BDT, মার্চেন্ট = আমাদের, status = completed, trx_id আগে ব্যবহৃত নয়।
- **Browser callback ও webhook একই handler** (`ProcessPaymentEvent`), যেটা আগে এলো সেটাই প্রসেস; অন্যটা idempotent (no-op)।
- **Provider-এ সফল কিন্তু আমাদের intent expired/failed:** টাকা পেয়েছি, তাই payment গ্রহণ (`late_success`), ফ্ল্যাগ, সাধারণ প্রয়োগ।
- **amount অমিল:** `payment.intent.amount_mismatch` = `accept_actual` (প্রকৃত গৃহীত amount wallet-এ/allocation) | `needs_review`। ডিফল্ট `accept_actual` + ফ্ল্যাগ।
- **অজানা অবস্থা** (execute টাইমআউট): "unknown" ধরে `ReconcilePendingIntents` জব ৫, ১৫, ৪৫ মিনিটে provider query করে; ২৪ ঘণ্টা পরেও অমীমাংসিত হলে ম্যানুয়াল কিউ।
- **ডাবল ক্লিক:** একই `(customer, purpose, amount)` সক্রিয় intent থাকলে নতুন না বানিয়ে আগেরটি পুনঃব্যবহার (`payment.intent.reuse_window_min`)।
- **Fee:** `payment.gateway.fee_bearer`। `customer` হলে intent amount = মূল্য + ফি, ledger-এ ফি আলাদা; `isp` হলে ফি `GATEWAY_FEE_EXPENSE`।
- **কার্ড:** hosted checkout, আমরা কার্ড ডেটা দেখি/রাখি না।

### ৫.৪ Intent-এর উদ্দেশ্য (`purpose`)
`invoice` (নির্দিষ্ট ইনভয়েস), `outstanding` (সব বকেয়া), `recharge` (প্যাকেজ দাম, মাস সংখ্যা), `wallet_topup`, `reseller_topup`, `connection_fee`। সফল হলে `PaymentService::receive` কে purpose সহ ডাকা হয়; recharge হলে wallet → রিচার্জ স্বয়ংক্রিয় (10 ডক §২০)।

## ৬. Webhook পাইপলাইন (কেন্দ্রীয়)
```
POST /hooks/{provider}/{tenant_token}
 1. দ্রুত যাচাই: signature/secret (প্রদানকারী যা দেয়), timestamp সহনশীলতা, IP allowlist (সমর্থিত হলে), rate limit
 2. gateway_webhook_inbox-এ raw সংরক্ষণ (🔑 provider+event_id unique; duplicate হলে 200 ফেরত, আর কিছু নয়)
 3. 200 OK দ্রুত
 4. queue: RouteWebhook -> tenant নির্ণয় (tenant_token, বা merchant_ref/intent থেকে)
 5. tenant DB-তে ProcessPaymentEvent (verify -> receive)
 6. inbox status: received -> routed -> processed | failed | ignored
 7. ব্যর্থতায় exponential backoff (১, ৫, ১৫ মিনিট, ১, ৬, ২৪ ঘণ্টা), শেষে dead + অ্যালার্ট
```
- **tenant_token:** প্রতি tenant+provider আলাদা, দীর্ঘ র‍্যান্ডম URL-অংশ; সন্দেহে রোটেট।
- **ক্রম অমিল:** `pending` বনাম `completed` উল্টো এলে অবস্থার precedence (`completed > pending > created`), পিছিয়ে যাওয়া অবস্থা উপেক্ষা।
- **প্রদানকারী webhook না দিলে:** callback + polling-ই যথেষ্ট; webhook পরিপূরক।
- **Replay:** event_id ও timestamp; পুরোনো টাইমস্ট্যাম্প প্রত্যাখ্যান।
- **Manual retry UI:** super-admin ও tenant admin (নিজের অংশ) failed/dead ঘটনা পুনঃচালাতে পারে।

## ৭. পথ B: মার্চেন্ট/পার্সোনাল নম্বরে পেমেন্ট (SMS-forward)
অনেক ছোট ISP কাস্টমারকে নিজের bKash/Nagad নম্বরে পাঠাতে বলে। কাস্টমারের টাকা আসে, কিন্তু সিস্টেম জানে না। সমাধান: ফোনে আসা কনফার্মেশন SMS সিস্টেমে পাঠিয়ে স্বয়ংক্রিয় মেলানো।

### ৭.১ SMS Forwarder অ্যাপ (Android)
- ISP স্টাফের ফোনে (যে ফোনে ISP-র bKash/Nagad সিম) ইনস্টল।
- **ডিভাইস নিবন্ধন:** tenant admin কোড দিয়ে জোড়া; ডিভাইস টোকেন (শুধু hash সংরক্ষিত), `sms_forwarder_devices`; প্রতি ডিভাইস/সিম একটি `money_account`-এ (নম্বর) বাঁধা।
- অনুমোদিত প্রেরক ID (যেমন `bKash`, `NAGAD`; কনফিগারযোগ্য) ছাড়া অন্য SMS পাঠায় না; সার্ভারও প্রেরক আবার যাচাই করে (অ্যাপকে বিশ্বাস নয়)।
- ঐ প্রেরকের **সব** SMS পাঠায়, শুধু টাকা-আসা নয়: send money, cash out, payment ইত্যাদি ডেবিটও। নইলে ব্যালান্স-চেইন (§৭.৪) মেলানো যায় না।
- প্রতিটি অনুরোধ HMAC স্বাক্ষরিত, ডিভাইস নম্বর/টাইমস্ট্যাম্প সহ; অফলাইনে কিউ করে পরে পাঠায় (idempotent)।
- ব্যাটারি/ইন্টারনেট বন্ধ থাকলে "ডিভাইস অফলাইন" অ্যালার্ট (heartbeat)।
> **বিতরণ সীমা:** Google Play SMS অনুমতির ব্যাপারে কড়া। প্লে স্টোরে পাবলিশ নীতিতে আটকাতে পারে; সরাসরি APK বিতরণ বা বিকল্প (notification listener) বিবেচনা করুন। নতুন Android সংস্করণে sideload করা অ্যাপের সংবেদনশীল অনুমতিতে বাড়তি বাধা ও Play Protect সতর্কতা থাকতে পারে; P0-তে বাস্তব ডিভাইসে (ISP-রা যে ফোন ব্যবহার করে) যাচাই বাকি। এটা native Android অ্যাপ (PWA দিয়ে SMS পড়া যায় না)।

### ৭.২ Parser
- প্রদানকারী-ভিত্তিক rule (`sms_parser_rules`: provider, version, regex, নমুনা SMS, active)।
- নিষ্কাশন: `trx_id`, `amount`, `sender_msisdn`, `type` (received/payment/cash-in/…), `sms_time`, `reference` (থাকলে), `balance` (থাকলে)।
- **অপরিচিত ফরম্যাট** সংরক্ষিত `unparsed` হিসেবে → অ্যাডমিন/সুপার-অ্যাডমিনকে অ্যালার্ট, rule আপডেট করে পুনঃপার্স।
- নমুনা SMS-ভিত্তিক টেস্ট স্যুট; প্রদানকারী ফরম্যাট বদলালে ধরা পড়ে।

### ৭.৩ Matching Engine
`incoming_payments` সৃষ্টির পর ম্যাচিং। "প্রত্যাশিত amount" = কাস্টমারের চলমান বকেয়া / রিচার্জ প্যাকেজ দাম (বা এর গুণিতক, `allow_multi_period` থাকলে) / রিসেলার top-up।
| শর্ত | Confidence |
|---|---|
| reference = কাস্টমার কোড/PPPoE ইউজার (অনন্য) ও amount = প্রত্যাশিত | ৯৯ |
| প্রেরক নম্বর ঠিক একজন কাস্টমারের (প্রাথমিক/অতিরিক্ত পেমেন্ট নম্বর) ও amount = প্রত্যাশিত | ৯৫ |
| আগে ম্যানুয়ালি শেখা alias ও amount মেলে | ৯৫ |
| reference মেলে, amount ভিন্ন | ৮০ |
| নম্বর অনন্য মিল, amount ভিন্ন | ৭০ |
| নম্বর একাধিক কাস্টমারে (পরিবার/ভাগ করা) ও amount একজনের সাথে মেলে | ৬০ (সাজেশন) |
| মিল নেই | ০ |
- `confidence ≥ payment.trx.auto_match_threshold` (ডিফল্ট ৯৫) ও **কোনো অস্পষ্টতা নেই** → **auto-match** → `PaymentService::receive`।
- মাঝারি → **unmatched কিউ**, সাজেশন সহ (UI মকআপে যেমন)।
- নিম্ন → unmatched।
- `payment.trx.auto_apply_max_minor`: এর চেয়ে বেশি amount স্বয়ংক্রিয় নয়, মানুষ নিশ্চিত করবে।
- `payment.trx.amount_tolerance_minor` (ডিফল্ট ০)।
- **শেখা alias:** স্টাফ ম্যানুয়ালি ম্যাচ করলে "এই নম্বর ভবিষ্যতে এই কাস্টমারের" প্রস্তাব, নিশ্চিত করলে `customer_payment_numbers`-এ।
- একই কাস্টমারে নম্বর বদল/দ্বিতীয় নম্বর যোগের UI।

### ৭.৪ জালিয়াতি ও ভুল (গুরুত্বপূর্ণ)
SMS জাল করা সম্ভব (প্রেরক নাম নকল), আর forwarder ফোন যার হাতে সেই স্টাফ inbox-এ জাল SMS ঢুকাতে পারে (insider ঝুঁকি)। তাই:
1. Auto-apply শুধু **বিপরীতযোগ্য ফলাফলে** (মেয়াদ বাড়ে, wallet জমা); বড় অঙ্কে মানুষের নিশ্চিতকরণ।
2. **ব্যালান্স-চেইন যাচাই (প্রাথমিক সংকেত, `payment.sms_forwarder.balance_chain = enforce`):** প্রতি নম্বরে আগের SMS-এর ব্যালান্স ± এই লেনদেনের amount = এই SMS-এর ব্যালান্স হতে হবে। জাল বা হারানো SMS চেইন ভাঙে। চেইন ভাঙলে ঐ নম্বরের auto-apply স্থগিত (ম্যানুয়াল কিউ) ও owner-কে অ্যালার্ট, যতক্ষণ না ফাঁক পূরণ (statement/স্ক্রিনশট আপলোড) বা owner স্পষ্টভাবে চেইন রিসেট করে। এজন্যই forwarder ডেবিট SMS-ও পাঠায় (§৭.১)।
3. **Statement reconcile** (§১০): SMS-ভিত্তিক পেমেন্ট প্রদানকারীর আসল স্টেটমেন্টের সাথে মিলিয়ে `verified` চিহ্ন; **অমিল = সন্দেহজনক**, সংশ্লিষ্ট পেমেন্ট ফ্ল্যাগড/প্রয়োজনে reversal। বাস্তবতা: মার্চেন্ট নম্বরে পোর্টাল-স্টেটমেন্ট পাওয়া যায়, কিন্তু **পার্সোনাল নম্বরে সাধারণত নিয়মিত মেশিন-পাঠযোগ্য স্টেটমেন্ট/API নেই**। তাই পার্সোনাল নম্বরে চেইন (২) প্রধান সুরক্ষা, আর owner-কে `payment.statement.reminder_days` অন্তর স্টেটমেন্ট/স্ক্রিনশট আপলোডের অনুস্মারক।
4. `trx_id` ফরম্যাট ও প্রদানকারী অনুযায়ী দৈর্ঘ্য যাচাই।
5. Forwarder ডিভাইস কেবল নিবন্ধিত ও সক্রিয়; অন্য সোর্স থেকে `sms_forward` গ্রহণ নয়।
6. একই `provider+trx_id` দ্বিতীয়বার → `duplicate` ও উপেক্ষা (এবং সন্দেহ হলে অ্যালার্ট)।
7. প্রতি `verified` না হওয়া পেমেন্টের বয়স দেখানো; সীমার (`payment.unverified.max_age_hours`) বেশি হলে রিপোর্ট।
8. **ব্যবসায়িক ঝুঁকি:** পার্সোনাল নম্বর ব্যবসায়িক সংগ্রহে ব্যবহার প্রদানকারীর নীতি ও লেনদেন-সীমায় আটকাতে পারে (risk register, 02 ডক §৮)। পণ্যে merchant/agent নম্বর ব্যবহারে উৎসাহ (যেখানে স্টেটমেন্ট পাওয়া যায়)।

## ৮. পথ C: ম্যানুয়াল ও অন্যান্য
- কাউন্টার/collector/রিসেলার/স্টাফ সবাই `PaymentService::receive`-এ, `channel` ও `money_account` সহ। কাউন্টারে নগদ নিতে খোলা **teller session** লাগে (`teller.session.required`); দিনশেষে collector-এর মতোই settlement (08 ডক)।
- পেমেন্ট নির্দিষ্ট সংযোগের জন্য হলে `target_connection` (collector/স্টাফ বাছাই, বা SMS reference-এ PPPoE ইউজার); নইলে multi-connection নীতি (10 ডক §৭)।
- **bKash/Nagad TrxID দিয়ে ম্যানুয়াল এন্ট্রি:**
  - `incoming_payments`-এ একই trx_id থাকলে → **লিংক শুধু তখনই** যখন amount মেলে **এবং** (প্রেরক নম্বর কাস্টমারের, অথবা incoming-টি এখনো unmatched ও কোনো কাস্টমারে যায়নি)। নইলে দুটোই `conflict` অবস্থায় ও "TrxID বিরোধ" কিউতে, দুই পক্ষ ফ্ল্যাগড।
    কারণ: স্টাফ টাইপো করলে (ABC123-এর বদলে ABC124) পরে অন্য কাস্টমারের আসল ABC124 এসে ভুল পেমেন্টে লিংক হয়ে যেত; আসল কাস্টমারের টাকা "হারাত" আর তার লাইন কাটত।
  - লিংক হলে নতুন টাকা নয় (ডবল গণনা এড়াতে)।
  - এখনো আসেনি হলে `payment.manual.trx_verification`:
    - `off`: সরল এন্ট্রি।
    - `flag` (ডিফল্ট): প্রয়োগ হয়, `unverified` ফ্ল্যাগ সহ; পরে SMS/statement এলে স্বয়ংক্রিয় যাচাই।
    - `hold`: পেমেন্ট `pending_verification`, মেলার পরে প্রয়োগ।
- Collector অফলাইন sync: `client_uuid` idempotency (10 ডক), TrxID থাকলে একই নিয়ম।
- ক্যাশ: যাচাইযোগ্য উৎস নেই; collector settlement ও audit দিয়ে নিয়ন্ত্রণ।
- রিসেলার wallet top-up: রিসেলার bKash করে ISP-কে, reference = রিসেলার কোড; একই match/claim পথ; অনুমোদনের পর `RESELLER_WALLET`-এ জমা।

## ৯. কাস্টমার ক্লেইম: "আমি পেমেন্ট করেছি"
SMS দেরিতে এলে বা ফোন বন্ধ থাকলে কাস্টমার নিজে TrxID জমা দিতে পারে (portal/অ্যাপ/SMS রিপ্লাই):
1. কাস্টমার: TrxID + প্রদানকারী + amount।
2. সিস্টেম `incoming_payments`-এ খোঁজে:
   - পাওয়া গেল ও unmatched ও amount মেলে → প্রেরক নম্বর কাস্টমারের (বা অতিরিক্ত নম্বর) হলে স্বয়ংক্রিয় প্রয়োগ; নম্বর ভিন্ন হলে manual review।
   - পাওয়া গেল ও আগেই ব্যবহৃত → প্রত্যাখ্যান।
   - পাওয়া গেল না → `payment_claims` সারি `awaiting` (TTL `payment.claim.ttl_hours`, ডিফল্ট ৭২); SMS/statement এলে স্বয়ংক্রিয় মিলিয়ে প্রয়োগ।
3. অপব্যবহার রোধ: সীমিত চেষ্টা (rate limit), একই TrxID একবারই, ভুল দাবির সংখ্যা ট্র্যাক, TTL-এর পরে `expired`, আর `payment.trx.max_age_hours`-এর চেয়ে পুরোনো TrxID দাবি গ্রহণ নয়। (এই বয়স-সীমা **শুধু claim-এ**; SMS/statement/gateway থেকে আসা প্রকৃত টাকার প্রমাণ কখনো বয়সের কারণে বাদ নয়, শুধু ফ্ল্যাগ। "টাকা এলে হারাবে না" নীতি।)
4. **দাবি স্বয়ংক্রিয় টাকা নয়:** `awaiting` অবস্থায় লাইন চালু করা `payment.claim.grant_temporary_days` (ডিফল্ট ০) কনফিগারযোগ্য promise-এর মতো।

## ১০. Reconciliation (প্রদানকারীর সাথে মেলানো)
| উৎস | কীভাবে |
|---|---|
| Provider report API (সমর্থিত হলে) | দৈনিক `FetchProviderReport` জব |
| স্টেটমেন্ট CSV/Excel (bKash/Nagad মার্চেন্ট/এজেন্ট পোর্টাল) | অ্যাডমিন আপলোড, parser |
| পার্সোনাল নম্বর (স্টেটমেন্ট সাধারণত নেই) | ব্যালান্স-চেইন (§৭.৪) প্রধান; মাসিক স্টেটমেন্ট/স্ক্রিনশট আপলোড অনুস্মারক |
Reconcile সবসময় **প্রতি `money_account` (নম্বর) আলাদা**; একাধিক নম্বর এক clearing-এ মিশে যায় না।
ফলাফল শ্রেণি:
1. **মিলেছে** → `verified`।
2. **প্রদানকারীতে আছে, আমাদের নেই** → টাকা এসেছে কিন্তু রেকর্ড হয়নি → `incoming_payments` তৈরি (source `statement`), unmatched কিউ।
3. **আমাদের আছে, প্রদানকারীতে নেই** → সন্দেহজনক (জাল SMS/ভুল TrxID) → ফ্ল্যাগ, মানুষের পর্যালোচনা।
4. **amount অমিল** → ফ্ল্যাগ।
**Settlement (প্রদানকারী থেকে ব্যাংক/ওয়ালেটে নিষ্পত্তি):** `gateway_settlements` (provider, money_account, period, gross, fee, net, bank_ref)। Journal: Dr BANK (net), Dr GATEWAY_FEE_EXPENSE (fee) / Cr BKASH_CLEARING (gross, `money_account` পার্টি)। প্রতি নম্বরের clearing ব্যালান্স সময়ের সাথে শূন্যের কাছাকাছি থাকা স্বাস্থ্য-সূচক।

## ১১. Refund, Reversal, Chargeback
- **Provider refund:** adapter `refund()`; সফল হলে payment `refunded` + ledger reversal/refund journal (10 ডক ৭)।
- **Refund পরবর্তী রিচার্জ:** আগে রিচার্জ হয়ে গেছে। নীতি `payment.refund.after_recharge`: `rollback_expiry` (মেয়াদ ফেরানো) | `deduct_wallet` | `manual`। ডিফল্ট `manual` (মানুষ দেখবে)।
- **Chargeback/Dispute** (কার্ড): ঘটনা inbox-এ, payment `disputed`, ফ্ল্যাগ ও হোল্ড; ফলাফল অনুযায়ী reversal।
- **ভুল TrxID ম্যাচ:** `unmatch` (reversal) ও পুনঃম্যাচ, audit সহ।

## ১২. ডেটা মডেল (সংযোজন)
08 স্কিমায় যোগ হওয়ার তালিকা:
| টেবিল | কলাম (মূল) |
|---|---|
| **payment_intents** | uuid, customer_id, purpose, target_ref (invoice/connection), amount_minor, fee_minor, provider, provider_ref, merchant_ref(unique), status, idempotency_key(unique), expires_at, redirect_url, meta, payment_id, created_at |
| **payment_events** | intent_id/payment_id, type, from_status, to_status, source (callback/webhook/poll/manual), raw_ref, at (অডিট) |
| **incoming_payments** (বিদ্যমান; বাড়তি কলাম) | `verified_at`, `verification_source` (statement/gateway/balance_chain), `device_id`, `money_account_id`, `balance_after_minor`, `chain_status` (`ok|broken|unknown`), `parser_version`, `claimed_by_claim_id`, `match_candidates` json; status-এ `conflict` |
| **payment_claims** | customer_id, provider, trx_id, amount_minor, status (`awaiting|matched|rejected|expired`), expires_at, matched_incoming_id |
| **customer_payment_numbers** | customer_id, msisdn, provider (nullable), source (`registered|learned`), confirmed_by, is_active |
| **sms_forwarder_devices** | name, token_hash, money_account_id, last_seen_at, sim_label, allowed_senders, last_balance_minor, chain_broken_at, status |
| **sms_parser_rules** | provider, version, pattern, sample, is_active (central, সব tenant-এ শেয়ার) |
| **gateway_settlements** | provider, period_from/to, gross_minor, fee_minor, net_minor, bank_ref, journal_id, status |
| **reconciliation_runs / items** | provider, date, matched/missing/mismatch counts, items json |
| **gateway_accounts** (বিদ্যমান) | বাড়তি: `owner` (`tenant|platform`), `webhook_token_hash`, `last_verified_at` |
Central `gateway_webhook_inbox` অপরিবর্তিত (`provider+event_id` unique)।

## ১৩. নিরাপত্তা
- Secret/credential এনক্রিপ্টেড; webhook token ও secret রোটেশন সমর্থন।
- সব endpoint HTTPS; HMAC/স্বাক্ষর যাচাইয়ে constant-time তুলনা।
- লগে ফোন নম্বর আংশিক মাস্ক, TrxID পূর্ণ (প্রয়োজনে সার্চ)।
- Callback/ফেরত URL-এ **কোনো সংবেদনশীল ডেটা বা amount ভরসা নয়**।
- রেট লিমিট: webhook, claim, forwarder।
- ডিভাইস টোকেন ও ক্লেইম endpoint-এ brute-force সুরক্ষা।
- Sandbox/live আলাদা credential ও আলাদা `mode`; test হলে payment `is_test` ও ledger-এ নয়।
- অ্যাডমিন অ্যাকশনে audit: ম্যানুয়াল ম্যাচ/আনম্যাচ/refund/ফ্ল্যাগ-সরানো।

## ১৪. UI প্রভাব
- **Payments → Unmatched:** সাজেশন, এক ক্লিক ম্যাচ, "নম্বরটি শিখে নাও", আনম্যাচ।
- **Payments → Unverified/Flagged:** যাচাই বাকি বা সন্দেহজনক তালিকা।
- **Payments → TrxID বিরোধ (conflict):** ম্যানুয়াল এন্ট্রি বনাম আসা SMS, পাশাপাশি তুলনা ও সমাধান।
- **ক্যাশ সেশন (teller):** খোলা/বন্ধ, প্রত্যাশিত বনাম জমা, settlement।
- **নম্বর-স্বাস্থ্য:** প্রতি bKash/Nagad নম্বরের ব্যালান্স-চেইন অবস্থা, শেষ SMS, স্টেটমেন্ট শেষ কবে আপলোড।
- **Gateway পেজ (settings):** সংযোগ পরীক্ষা, webhook URL কপি, শেষ সফল ঘটনা, sandbox/live।
- **Forwarder ডিভাইস:** নিবন্ধন কোড, অনলাইন/অফলাইন, শেষ SMS সময়।
- **Reconcile:** স্টেটমেন্ট আপলোড, ফলাফল।
- **কাস্টমার পোর্টাল:** "পরিশোধ" → পেজ; "যাচাই হচ্ছে" অবস্থা; "আমি bKash করেছি" ফর্ম; রসিদ।
- **ড্যাশবোর্ড "আপনার করণীয়":** unmatched সংখ্যা ও বয়স, unverified, offline forwarder, failed webhooks।

## ১৫. Edge Case
- Provider সফল, আমাদের DB ব্যর্থ (টাকা এসেছে, প্রয়োগ হয়নি): inbox-এ raw থাকে, retry জব; ব্যর্থতা চলতে থাকলে অ্যালার্ট (এটাই সবচেয়ে গুরুতর, তাই `dead` ঘটনা নিয়মিত পর্যালোচনা)।
- কাস্টমার টাকা পাঠাল ভুল ISP-র নম্বরে বা ভুল কাস্টমার-ID রেফারেন্সে।
- একই নম্বর থেকে একই amount দুইবার (দুই আলাদা TrxID): দুটোই বৈধ (দুই মাস বা ডুপ্লিকেট?) → অতিরিক্তটি wallet-এ, নীতি অনুযায়ী।
- Tenant গেটওয়ে credential বদলাল/অবৈধ: verify ব্যর্থ, অ্যালার্ট, পুরোনো pending intent সংরক্ষিত।
- Provider ডাউন: "অনলাইন পেমেন্ট সাময়িক বন্ধ" ও ক্লেইম/ম্যানুয়াল বিকল্প।
- SMS বিলম্বে (ঘণ্টা) আসে: claim ও TTL।
- ফোন বদল/সিম পরিবর্তন: forwarder পুনঃনিবন্ধন, ব্যবধানের SMS statement reconcile থেকে পূরণ; ব্যালান্স-চেইন owner-এর নিশ্চিতকরণে নতুন করে শুরু।
- Forwarder কয়েক দিন অফলাইন, পরে পুরোনো SMS একসাথে এলো: সব গ্রহণ (বয়স-সীমা নেই), চেইন ক্রমে যাচাই, ফ্ল্যাগ "দেরিতে আসা"।
- স্টাফের ম্যানুয়াল TrxID ও পরে আসা SMS-এর amount/প্রেরক মেলে না: `conflict` কিউ (§৮)।
- জাল SMS inbox-এ ঢুকানো: ব্যালান্স-চেইন ভাঙে → ঐ নম্বরের auto-apply স্থগিত।
- একই TrxID বিভিন্ন provider-এ: কী `provider+trx_id`।
- ঘড়ির পার্থক্য: provider টাইমস্ট্যাম্প আমাদের `received_at` থেকে আলাদা রেখে সংরক্ষণ।
- রিসেলার top-up ও কাস্টমার পেমেন্ট একই নম্বরে মিশে যাওয়া: reference বা পূর্বনির্ধারিত রিসেলার নম্বর দিয়ে আলাদা।
- চেকআউটে পেমেন্ট করে ব্রাউজার বন্ধ: webhook/poll দিয়ে ঠিকই প্রয়োগ।

## ১৬. পর্যবেক্ষণ (Observability)
মেট্রিক: auto-match হার, unmatched বয়স (মিডিয়ান/সর্বোচ্চ), webhook লেটেন্সি ও ব্যর্থতা হার, forwarder অনলাইন %, verified হার, dead ঘটনা সংখ্যা, clearing অ্যাকাউন্ট ব্যালান্স।
অ্যালার্ট: dead webhook, unparsed SMS, forwarder অফলাইন > N মিনিট, unmatched > ২৪ ঘণ্টা, reconcile অমিল, signature ব্যর্থতার ঢেউ।
সব ঘটনায় `correlation_id` (intent/trx) সারা পথে।

## ১৭. কনফিগারেশন (নতুন/ব্যবহৃত)
বিদ্যমান: `payment.trx.auto_match`, `.auto_match_threshold`, `.match_keys`, `.max_age_hours`, `payment.gateway.fee_bearer`, `payment.manual.edit_window_hours`।
নতুন (09 ডকে যোগ হয়েছে): `payment.sms_forwarder.balance_chain`, `payment.statement.reminder_days`, `payment.multi_connection.order`, `teller.session.required`, `teller.settlement.cycle`, `payment.intent.ttl_minutes`, `payment.intent.reuse_window_min`, `payment.intent.amount_mismatch`, `payment.claim.enabled`, `payment.claim.ttl_hours`, `payment.claim.grant_temporary_days`, `payment.trx.auto_apply_max_minor`, `payment.trx.amount_tolerance_minor`, `payment.manual.trx_verification`, `payment.unverified.max_age_hours`, `payment.sms_forwarder.allowed_senders`, `payment.refund.after_recharge`, `payment.reconcile.provider_pull`।

## ১৮. টেস্ট
| গ্রুপ | কেস |
|---|---|
| Exactly-once | একই webhook ১০ বার; callback+webhook দুটোই; ক্রম উল্টো; প্রসেসের মাঝে ক্র্যাশ ও retry → লেজার একই |
| Verify | amount/মার্চেন্ট অমিল; provider "failed" কিন্তু callback "success" (জাল); পুরোনো timestamp |
| Late success | intent expired পরে টাকা এলো |
| Matching | প্রতিটি confidence সারি; পরিবার-ভাগ করা নম্বর; শেখা alias; threshold সীমা |
| SMS | parser নমুনা সব ফরম্যাট; unparsed; duplicate SMS; জাল SMS বনাম statement reconcile; **ব্যালান্স-চেইন** (ঠিক, ভাঙা, ডেবিট SMS সহ, দেরিতে আসা ক্রমহীন SMS) |
| ম্যানুয়াল ও SMS দ্বৈত | স্টাফ ম্যানুয়াল এন্ট্রি + পরে SMS → একবারই গণনা; **টাইপো-TrxID-তে অন্যের পেমেন্ট লিংক হয় না (`conflict`)** |
| Claim | আগেই আসা SMS; পরে আসা SMS; ভুল TrxID; rate limit |
| Reconcile | চার শ্রেণি |
| Refund | রিচার্জের আগে ও পরে |
| নিরাপত্তা | ভুল signature, টোকেন ছাড়া forwarder, tenant isolation (tenant A-র token-এ B-র ডেটা) |
| প্রপার্টি-ভিত্তিক | যেকোনো ঘটনা-মিশ্রণ/পুনরাবৃত্তির পর: `Σ গৃহীত টাকা` = `Σ payments` ও clearing-এর সাথে সামঞ্জস্য |
**সিমুলেটর:** `FakeGateway` (নিয়ন্ত্রিত সাফল্য/ব্যর্থতা/বিলম্ব) ও `FakeSmsDevice` তৈরি করা, যাতে CI-তে পুরো পথ চলে।

## ১৯. বাস্তবায়ন ক্রম (roadmap সমন্বয়)
(02 roadmap-এর সাথে মিলিয়ে)
1. **Phase 4:** `PaymentService` + ম্যানুয়াল পথ (C) + teller session + `money_accounts` + `incoming_payments` ও matching ও unmatched/conflict UI + claim।
2. **Phase 4:** SMS forwarder + parser (bKash/Nagad পার্সোনাল/মার্চেন্ট নম্বর) + ব্যালান্স-চেইন + statement CSV reconcile।
3. **Phase 6:** রিসেলার top-up (match/claim পথে) ও রিসেলার পেমেন্ট চ্যানেল।
4. **Phase 7a:** প্রথম অনলাইন gateway adapter (bKash, merchant অনুমোদন সাপেক্ষ), তারপর Nagad, তারপর aggregator (SSLCommerz/aamarPay); `payment_intents`, refund/chargeback, provider-pull reconcile।
> পাইলট ISP যদি এখন legacy সফটওয়্যারে অনলাইন gateway ব্যবহার করে, তবে P6-এ সেটা থাকবে না: P0-তে "Pilot parity subset" নির্ধারণে এটা মিলিয়ে দেখুন (02 ডক)।
> মূল প্ল্যানে "Online payment gateway" ছিল Phase 6-এ। সুপারিশ বহাল: **পথ B (SMS-forward) আগে**, কারণ ছোট ISP-র বাস্তবতায় এটাই সবচেয়ে বেশি কাজে লাগবে এবং মার্চেন্ট অনুমোদনের অপেক্ষা ছাড়াই করা যায়।

## ২০. খোলা প্রশ্ন
1. প্রথম কোন gateway: bKash নাকি aggregator (SSLCommerz/aamarPay)? কোনো মার্চেন্ট আবেদন আছে কি?
2. মার্চেন্ট অ্যাকাউন্ট মডেল ১ (ISP-র) নাকি ২ (প্ল্যাটফর্মের)? আইনি পরামর্শ নেওয়া হয়েছে কি? (আইনজীবীর প্রশ্ন, পার্সোনাল নম্বরের ঝুঁকি সহ: [15-decision-pack.md](15-decision-pack.md) §খ.৫, §খ.৭)
3. SMS forwarder অ্যাপ কীভাবে বিতরণ (APK/Play Store/বিকল্প)?
4. bKash/Nagad মার্চেন্ট পোর্টাল স্টেটমেন্টের আসল ফরম্যাট নমুনা সংগ্রহ।
5. কাস্টমারের কাছ থেকে gateway ফি নেওয়া হবে কি?
6. অনুমোদিত auto-apply সর্বোচ্চ amount কত (ডিফল্ট প্রস্তাব: একটি প্যাকেজ মূল্যের ৩ গুণ)?
