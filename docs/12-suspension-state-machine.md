# Suspension State Machine ডিজাইন

সম্পর্কিত: [10-billing-engine.md](10-billing-engine.md) (সিদ্ধান্তের উৎস §৯, §২০.৭), [11-payment-flow.md](11-payment-flow.md), [08-db-schema.md](08-db-schema.md), [09-configuration.md](09-configuration.md)
> রাউটারের নির্দিষ্ট কমান্ড (RouterOS-এর পথ/ফিল্ড) এখানে ধাপের নামে বর্ণিত; আসল কমান্ড driver বাস্তবায়নে RouterOS সংস্করণ মিলিয়ে যাচাই করতে হবে।

## ১. সমস্যাটা কেন কঠিন
"বকেয়া হলে লাইন কাটো, টাকা দিলে চালু করো", এই সরল কথার ভেতরে লুকানো ঝুঁকি:
1. **একাধিক কারণ একসাথে:** বকেয়া + ম্যানুয়াল ব্লক। টাকা দিলে কি ম্যানুয়াল ব্লকও উঠবে? (উঠবে না।)
2. **ভুল কাটা সবচেয়ে ব্যয়বহুল:** বাগ বা ভুল সেটিংয়ে হাজার কাস্টমারের লাইন এক রাতে কাটতে পারে।
3. **দৌড় (race):** suspend কমান্ড কিউতে, এর মধ্যে টাকা এল। দেরিতে চলা suspend ভুলভাবে লাইন কেটে দিতে পারে।
4. **টাকা এসেছে কিন্তু সিস্টেম জানে না:** SMS forwarder বন্ধ, webhook আটকে। এই অবস্থায় suspend অন্যায়।
5. **রাউটার ডাউন/ধীর:** DB বলছে suspended, রাউটারে চালু। বা উল্টো।
6. **ব্যাখ্যা:** সাপোর্ট জানতে চায় "কেন কাটা, পরে কী হবে?"

সমাধানের মূল ধারণা: **একটি বিশুদ্ধ সিদ্ধান্ত-ফাংশন + কারণের সেট + সংস্করণযুক্ত কমান্ড + নিরাপত্তা বেষ্টনী।**

## ২. মডেল: কারণ (holds) থেকে অবস্থা
### ২.১ তিনটি আলাদা ধারণা
| ধারণা | কী | কে ঠিক করে |
|---|---|---|
| **Lifecycle** | `pending, active, paused, terminated` (সংযোগের জীবনচক্র) | ব্যবসায়িক ঘটনা |
| **Holds** | সক্রিয় কারণের সেট (কেন সীমিত) | সিস্টেম/মানুষ |
| **Service level** | `full`, `restricted`, `disabled` (নেটওয়ার্কে কী হবে) | **holds থেকে গণনা** |

> Service level কখনো সরাসরি সেট করা হয় না। শুধু holds যোগ/সরানো হয়, level নিজে বের হয়।

### ২.২ Hold-এর ধরন (`connection_holds`)
| `reason_code` | সূত্র | স্তর | কে সরায় |
|---|---|---|---|
| `billing_overdue` | ইনভয়েস overdue | ladder অনুযায়ী (restricted → disabled) | পেমেন্ট/ছাড় (স্বয়ংক্রিয়) |
| `validity_expired` | recharge মেয়াদ শেষ | ladder অনুযায়ী | রিচার্জ (স্বয়ংক্রিয়) |
| `reseller_funds` | রিসেলার ব্যালান্স সীমার নিচে | নীতি অনুযায়ী | ব্যালান্স ফেরা |
| `kyc_pending` | KYC অসম্পূর্ণ (নীতি থাকলে) | restricted | অনুমোদন |
| `manual_admin` | স্টাফ ব্লক করল | disabled (বা বাছা) | স্টাফ |
| `abuse_legal` | অপব্যবহার/আইনি নির্দেশ | disabled | অনুমোদিত রোল |
| `fraud_hold` | সন্দেহজনক পেমেন্ট | restricted/disabled | স্টাফ |
| `customer_pause` | কাস্টমার অনুরোধে বিরতি | disabled | তারিখে/স্টাফ |
| `migration_hold` | migration-এ হাত না দেওয়ার জন্য | (কোনো কমান্ড নয়) | cutover |
- সক্রিয় hold-এর unique: `(connection_id, reason_code)`।
- বিলিং-সংক্রান্ত hold গুলো **সিস্টেম-পরিচালিত**; স্টাফ মুছতে পারে না (ছাড় দিতে হলে promise/exempt/ছাড় ব্যবহার)।

### ২.৩ গণনার নিয়ম (বিশুদ্ধ ফাংশন)
```
ServiceStateResolver::resolve(connection, now) -> {level, reasons[], next_change_at?}

যদি lifecycle in (pending, terminated)       -> disabled / কমান্ড নয় (আলাদা নিয়ম)
যদি migration_hold সক্রিয়                     -> NO_OP (কিছুই করো না)
level = max( প্রতিটি সক্রিয় hold-এর স্তর )   (disabled > restricted > full)
যদি কোনো hold নেই                              -> full
```
বিলিং hold-এর স্তর সময়ের সাথে বদলায় (ladder, ৩ নম্বর)। এই ফাংশনের কোনো পার্শ্বপ্রভাব নেই, তাই পুরোপুরি unit-test যোগ্য।

### ২.৪ অবস্থা-চিত্র
```mermaid
stateDiagram-v2
  [*] --> pending
  pending --> active : activation (প্রথম পেমেন্ট/অনুমোদন)
  state active {
    [*] --> full
    full --> restricted : hold(restricted) যোগ
    full --> disabled : hold(disabled) যোগ
    restricted --> disabled : escalation বা কঠিন hold
    restricted --> full : সব hold মুক্ত
    disabled --> restricted : কঠিন hold গেল, নরম আছে
    disabled --> full : সব hold মুক্ত
  }
  active --> paused : customer_pause
  paused --> active : বিরতি শেষ
  active --> terminated : terminate (নিশ্চিত)
  terminated --> active : reinstate (সীমিত সময়ে)
  terminated --> [*]
```

## ৩. বিলিং Hold-এর Escalation Ladder
### ৩.১ সময়রেখা
`suspend.escalation` (কনফিগারযোগ্য তালিকা)। ডিফল্ট:
| ধাপ | শুরু | স্তর | কী ঘটে |
|---|---|---|---|
| ০ | overdue/মেয়াদ শেষের আগে | full | রিমাইন্ডার SMS (`-৩, -১, ০` দিন) |
| ১ | `due/expiry + grace` পেরোনোর প্রথম দৈনিক রানে | **restricted** | walled garden; SMS: "বিল দিন, পেজ খুলুন" |
| ২ | ধাপ ১-এর ৭ দিন পরে (`suspend.escalation`-এর `{after_days: 7, level: disabled}`) | **disabled** | secret disable + সেশন কাটা; SMS |
| ৩ | `terminate_notice_days` (ডিফল্ট ৬০) পরে | disabled | "terminate প্রার্থী" তালিকা + অ্যাডমিন বিজ্ঞপ্তি (স্বয়ংক্রিয় terminate ডিফল্ট বন্ধ) |
`suspend.escalation` ladder-এর **একমাত্র উৎস**। `suspend.action` শুধু preset শর্টকাট, যা escalation-এ মান বসায়:
- `restricted_profile` = শুধু ধাপ ১ (disabled-এ যায় না)
- `disable_secret` = ধাপ ১ বাদ, সরাসরি disabled
- `both` = ডিফল্ট ladder
terminate-প্রার্থীর দিন-গণনা শুধু `suspend.terminate_notice_days` (আগের `expire.delete_after_days` বাদ)।

### ৩.২ উদাহরণ (recharge মডেল)
`expires_on = ১৫ জানুয়ারি ২০২৭`, `grace_days = ২`, ডিফল্ট ladder, জব ১০:০০ (`suspend.time_of_day`; অফিস সময়ে, যাতে সাপোর্ট ও পেমেন্ট ডেস্ক প্রস্তুত, SMS quiet hours-এ আটকায় না, আর held ব্যাচ অনুমোদন করা যায়)।
| সময় | ঘটনা |
|---|---|
| ১২, ১৪, ১৫ জানুয়ারি | reminder SMS (`expires_on`-এর -৩, -১, ০) |
| ১৬, ১৭ জানুয়ারি | grace; লাইন চালু (এ সময় দিলে মেয়াদ ১৫ জানুয়ারি থেকে এগোয়, 10 ডক §২০.৪) |
| ১৭ জানুয়ারি ~১০:০০ | `warn_before_hours=২৪`-এর SMS: "কাল লাইন সীমিত হবে" (পাঠানো না গেলে `suspend.require_warning_sent` গার্ড) |
| **১৮ জানুয়ারি ১০:০০** | `validity_expired` hold → **restricted** (profile বদল + সেশন কাটা) |
| ২০ জানুয়ারি ১১:০০ | কাস্টমার bKash করল → রিচার্জ (লাইন সীমিত ছিল, তাই ২০ জানুয়ারি থেকে, grace-এর চালু ২ দিন বাদ → মেয়াদ ১৮ ফেব্রুয়ারি; 10 ডক §২০.৪) → hold মুক্ত → **full** (১–২ মিনিটে) |
| (পেমেন্ট না হলে) ২৫ জানুয়ারি ১০:০০ | ধাপ ২: **disabled** |
| (তবুও না হলে) ১৯ মার্চ | terminate-প্রার্থী তালিকা |
তারিখ গণনা: ১৮ জানুয়ারি + ৭ = ২৫ জানুয়ারি; ১৮ জানুয়ারি + ৬০ = ১৯ মার্চ ২০২৭ (ফেব্রুয়ারি ২৮ দিন)।

### ৩.৩ ইনভয়েস-ভিত্তিক (`postpaid`/`prepaid_invoice`)
একই ladder; ধাপ ১ শুরু = সবচেয়ে পুরোনো unpaid ইনভয়েসের `due_date + grace` পেরোনোর পর। overdue_amount ≥ `suspend.min_due_minor`।

## ৪. সিদ্ধান্তের ট্রিগার ও একক প্রবেশদ্বার
সব কিছু একই Service-এ:
```php
ConnectionStateService::reevaluate(Connection $c, Trigger $t): void
```
| ট্রিগার | কখন |
|---|---|
| `NightlySweep` (`EvaluateDue`/`EvaluateExpiry`) | প্রতিদিন নির্ধারিত সময় |
| `PaymentCompleted` / `RechargeApplied` | পেমেন্ট ও রিচার্জে |
| `PaymentReversed` | reversal (পরের রানেই কার্যকর; ১০ ডক) |
| `PromiseCreated/Expired`, `ExemptChanged` | ছাড় |
| `HoldAdded/Removed` | স্টাফ, KYC, রিসেলার ইত্যাদি |
| `PackageChanged` | profile বদল |
| `ResellerFundsChanged` | ব্যালান্স |
| `ManualOverride` | অ্যাডমিন |
| `ReconcileDrift` | রাউটার-DB অমিল |
প্রতিটি কল: `resolve()` → বর্তমান `desired_level`-এর সাথে তুলনা → বদল হলে **একটি transaction-এ** (১) hold আপডেট (২) `desired_level` ও `state_version` বাড়ানো (৩) `connection_events` (৪) `network_commands` (outbox) (৫) SMS outbox। commit-এর পরে dispatch।

## ৫. নেটওয়ার্ক কমান্ড ও সংস্করণ
### ৫.১ লক্ষ্য-অবস্থা কমান্ড, toggle নয়
প্রতিটি কমান্ড "অবস্থা সেট করো", "উল্টে দাও" নয়, তাই বারবার চালালেও নিরাপদ।
| লক্ষ্য | ধাপ (ক্রমানুসারে) | যাচাই |
|---|---|---|
| **restricted** | ১. secret-এর profile = restricted profile ২. সক্রিয় সেশন কাটা (পুনঃসংযোগে নতুন profile) | সেশন restricted pool/profile-এ কি না |
| **disabled** | ১. secret disable ২. সক্রিয় সেশন কাটা | সক্রিয় সেশন নেই |
| **full** | ১. secret enable ২. মূল প্যাকেজ profile সেট ৩. সেশন কাটা (শুধু আগে restricted/disabled অবস্থায় সেশন থাকলে) | সেশন মূল profile-এ বা কাস্টমার পুনঃসংযোগ অপেক্ষা |
- Static-IP/hotspot/অন্য সংযোগে একই `applyServiceLevel(connection, level)` ইন্টারফেস, driver নিজের উপায় (address-list/firewall/queue) নেয়।
- কমান্ড একই সংযোগের জন্য **ক্রমযুক্ত** (`sequence_no`), প্রতি router-এ per-router লক (Phase 3)।

### ৫.২ State Version: দৌড় ঠেকানো
- `connections.state_version` প্রতি reevaluate-এ বদলালে বাড়ে।
- প্রতিটি `network_command` বহন করে `state_version` ও `target_level`।
- কমান্ড চালানোর ঠিক আগে: `command.state_version < connection.state_version` → **`superseded`, না চালিয়ে বাদ**।
- কমান্ড কী: `svc:{connection_id}:{state_version}:{step}` (🔑 unique)।

**উদাহরণ ১ (দৌড়):** ১০:০০ জব suspend কমান্ড কিউতে দিল (version ৭), রাউটার ধীর। ১০:০২ কাস্টমার পেমেন্ট করল → reevaluate → hold মুক্ত → version ৮, target full। suspend কমান্ড চালু হওয়ার আগে version ৭ < ৮ দেখে **বাদ**। কাস্টমারের লাইন কখনো কাটেনি; শুধু (যদি আগে কিছু হয়ে থাকে) full কমান্ড চলে, রাউটারে ইতিমধ্যে full থাকলে no-op।

### ৫.৩ অগ্রাধিকার
Queue: `network-high` (reactivation), `network-normal` (suspend/restrict), `network-low` (reconcile)। টাকা দিয়েছে অথচ লাইন চালু হয়নি, সবচেয়ে ক্ষতিকর।

### ৫.৪ ব্যর্থতা
| ঘটনা | আচরণ |
|---|---|
| রাউটার unreachable | exponential retry; `sync_status = pending`; circuit breaker খুললে একই router-এর বাকি কমান্ড অপেক্ষায় |
| কমান্ড ব্যর্থ ৫ বার | `dead`, অ্যালার্ট, সংযোগ `sync_status = failed`, UI-তে লাল ব্যাজ |
| **reactivation ব্যর্থ** | **উচ্চ অগ্রাধিকার অ্যালার্ট** (পেমেন্টকৃত কাস্টমার), ম্যানুয়াল retry বোতাম, প্রয়োজনে স্টাফ সরাসরি আমাদের UI-তে `force_sync` |
| suspension ব্যর্থ | কম জরুরি; retry চলতে থাকে; অ্যালার্ট দৈনিক সারাংশে |
| কমান্ড সফল কিন্তু যাচাই ব্যর্থ | আবার চেষ্টা; তারপর `failed` |
| রাউটার ফিরে এল | মুলতুবি কমান্ড ক্রমে চলে (superseded হলে বাদ) |

### ৫.৫ Reconciliation (প্রতি ১৫ মিনিট, কনফিগারযোগ্য)
- রাউটার থেকে secret অবস্থা/profile/সক্রিয় সেশন পড়ে `actual_level` নির্ণয়; সব ফল `reconcile_findings`-এ।
- **দুই ধরনের অমিল, দুই নীতি:**
  - **আমাদের drift** (আমাদের কমান্ড ব্যর্থ/অসম্পূর্ণ, রাউটার আগের অবস্থায়): `network.reconcile.auto_fix` (ডিফল্ট true) → আবার কমান্ড।
  - **বাহ্যিক পরিবর্তন** (শেষ যাচাইয়ের পরে কেউ রাউটারে হাতে secret enable/disable/profile বদলেছে; আমাদের কোনো কমান্ড নেই): নীতি `network.reconcile.on_external_change` = `revert` | `adopt` | `alert_only`, cutover-এর পরে ডিফল্ট **`revert`**। কারণ: স্টাফ Winbox থেকে বকেয়াদারের লাইন চালু করে নগদ পকেটে রাখতে পারে; শুধু alert দিলে সেটা চলতেই থাকে।
- **অচেনা secret/সেশন** (`unknown_secret`): রাউটারে এমন PPPoE secret বা সক্রিয় সেশন যা আমাদের DB-তে নেই (সিস্টেমের বাইরে কাস্টমার = টাকা লিক)। স্থায়ী চেক, শুধু migration-এ নয়; নীতি `network.reconcile.unknown_secret` (ডিফল্ট `alert`)।
- **রিপোর্ট owner-কে:** "বাহ্যিক পরিবর্তন ও অচেনা secret" দৈনিক রিপোর্ট `network.reconcile.report_to` (ডিফল্ট owner) রোলে, যে স্টাফ রাউটারে হাত দিতে পারে তাকে নয়। রাউটারে কে লগইন করেছিল (RouterOS লগ পাওয়া গেলে) সংযুক্ত।
- Shadow/`write_owner=legacy` router-এ কখনো `revert` নয়।

## ৬. নিরাপত্তা বেষ্টনী (ভুল-কাটা প্রতিরোধ)
### ৬.১ Blast-radius সীমা
সমস্যা: `calendar_month` + `prepaid_invoice`-এ প্রায় সবার due একই দিনে, তাই grace পেরোনোর দিনে ২০–৪০% একসাথে প্রার্থী হয়। স্থির ১০% সীমা প্রতি মাসেই ট্রিগার করত, আর অ্যাডমিন না দেখে "approve" করা শিখত (গার্ড অকেজো)।
নিয়ম (`suspend.blast_radius.mode = baseline`, ডিফল্ট):
- **প্রত্যাশিত সংখ্যা** = গত ৩ সাইকেলে একই সাইকেল-দিনে নতুন সীমিত সংখ্যার গড় (recharge-এ একই সপ্তাহ-দিনের গড়)।
- আজকের নতুন প্রার্থী > প্রত্যাশিত × (১ + `tolerance_percent`, ডিফল্ট ৩০%) **অথবা** > `suspend.max_per_run` হলে held।
- ইতিহাস না থাকলে (প্রথম ৩ সাইকেল) `suspend.max_batch_percent` (১০%) ব্যবহার।
Held হলে:
- **কিছুই কাটে না;** রান `held_for_approval`
- অ্যাডমিন বিজ্ঞপ্তি + তালিকা প্রিভিউ, **আগের সাইকেলের সাথে তুলনা** ("গত মাসে এই দিনে ৪১২, আজ ১,৯৮০") ও কারণ-ভিত্তিক ভাগ (নতুন নিয়ম? নতুন ইনভয়েস? ingestion?)
- অ্যাডমিন অনুমোদন দিলে চলে, বা নিয়ম/ডেটা ঠিক করে পুনরায় চালায়
(স্বাভাবিক মাসিক বড় ব্যাচ baseline-এর মধ্যে থাকে বলে held হয় না; held হলে সেটা সত্যিই অস্বাভাবিক, তাই অ্যাডমিন মনোযোগ দেয়।)

### ৬.২ Pre-notification (আগের দিনের প্রিভিউ)
`suspend.preview_notify`: কাল যাদের সীমিত করা হবে তাদের তালিকা অ্যাডমিন/collector-কে (ড্যাশবোর্ড ও ঐচ্ছিক SMS)। সবাই শেষ মুহূর্তে আদায় করার সুযোগ পায়, ভুলও ধরা পড়ে।

### ৬.৩ Payment-ingestion স্বাস্থ্য-গেট
টাকা এসেছে কিন্তু জানি না, এই সম্ভাবনা থাকলে অন্যায় কাটা হবে। তাই `suspend.pause_when_ingestion_unhealthy` (ডিফল্ট true): নিচের যেকোনোটি সত্য হলে **ওই রানে প্রভাবিতদের নতুন suspend বন্ধ** ও অ্যাডমিন সতর্কতা:
- SMS forwarder ডিভাইস `N` ঘণ্টার বেশি অফলাইন, বা তার নম্বরের ব্যালান্স-চেইন ভাঙা
- `dead`/অপ্রসেসড webhook ঘটনা আছে
- unparsed SMS জমে আছে
- gateway callback ব্যর্থতার হার অস্বাভাবিক
(প্রদানকারী ডাউন থাকাও সংকেত।)
**পরিধি ও সীমা:**
- `suspend.ingestion_gate.scope = per_money_account` (ডিফল্ট): শুধু সেই কাস্টমাররা বাদ যারা ঐ অস্বাস্থ্যকর নম্বরে সাধারণত টাকা দেয় (পেমেন্ট ইতিহাস/শেখা নম্বর থেকে); বাকিদের রান স্বাভাবিক।
- `suspend.ingestion_gate.max_pause_hours` (ডিফল্ট ৪৮): এর বেশি gate suspend আটকাবে না; তারপর owner-কে এসকেলেশন, আর owner-এর স্পষ্ট সিদ্ধান্ত (চালাও / আরও স্থগিত, কারণসহ, audit)। কারণ: নইলে স্টাফ ইচ্ছাকৃতভাবে forwarder ফোন বন্ধ রেখে পরিচিতদের অনির্দিষ্টকাল রক্ষা করতে পারত।

### ৬.৪ Unmatched-সম্ভাবনা বাদ
`suspend.skip_if_unmatched_candidate`: কাস্টমারের ফোন/amount-এর সাথে মেলে এমন **unmatched পেমেন্ট** (confidence ≥ ৬০) থাকলে ওই কাস্টমারকে এই রানে বাদ ও স্টাফকে "এই পেমেন্ট ম্যাচ করুন" নোটিস। একই কাস্টমার সর্বোচ্চ `suspend.unmatched_skip.max_runs` (ডিফল্ট ২) রান বাদ; তারপর স্বাভাবিক নিয়ম, আর অমীমাংসিত unmatched owner-এর রিপোর্টে।

### ৬.৫ বাদ দেওয়ার তালিকা
সক্রিয় `suspension_exemptions` (VIP/কর্পোরেট/সরকারি; **কারণ ও মেয়াদ বাধ্যতামূলক, `service.exempt` অনুমতি**, customer tag দিয়ে নয়, কারণ ট্যাগ সাপোর্ট-স্টাফও বদলাতে পারে), `notify_only` মোড (শুধু SMS, কোনো কমান্ড নয়), ছুটির দিন (`weekdays_off`), সক্রিয় promise, খোলা outage-ঘটনা (এলাকা জুড়ে সমস্যার সময় বকেয়ার জন্য কাটা অন্যায়: `suspend.pause_during_outage`)। মাসিক "suspension-ছাড়" রিপোর্ট owner-কে (09 ডক §৪)।

### ৬.৫ক সতর্কবার্তা-গার্ড
`suspend.require_warning_sent` (ডিফল্ট true): pre-restrict SMS পাঠানো না গেলে (SMS ক্রেডিট শেষ, gateway ব্যর্থ) ওই কাস্টমার সেই রানে বাদ; পরপর ২ রানের বেশি নয়, তারপর owner-কে অ্যালার্ট ও স্বাভাবিক নিয়ম। OTP-র জন্য `sms.otp_reserve_credits` আলাদা রাখা।

### ৬.৬ Dry-run/Simulation
নিয়ম বদলানোর পরে "আজ চালালে কী হতো" প্রিভিউ (09 ডক §১)। Shadow mode-এ এই ইঞ্জিনই parity রিপোর্ট দেয়।

## ৭. পুনরায় চালু (Reactivation)
```mermaid
sequenceDiagram
  participant P as PaymentService
  participant S as ConnectionStateService
  participant Q as Queue (network-high)
  participant R as Router
  participant C as কাস্টমার
  P->>S: PaymentCompleted / RechargeApplied
  S->>S: reevaluate -> resolve()
  Note over S: billing hold মুক্ত; অন্য hold আছে?
  alt অন্য hold নেই
    S->>Q: commands (version N+1, target full)
    Q->>R: enable secret, মূল profile, সেশন কাটা
    R-->>Q: ok
    Q->>S: sync_status = in_sync
    S->>C: SMS "লাইন চালু হয়েছে"
  else অন্য hold আছে (যেমন manual_admin)
    S->>C: SMS "পেমেন্ট গৃহীত; সংযোগ অন্য কারণে বন্ধ, যোগাযোগ করুন"
  end
```
শর্ত `reactivate.required_paid`:
- `full`: সংশ্লিষ্ট বিলিং hold-এর মূল কারণ মুক্ত (overdue = ০ বা রিচার্জ হয়েছে) → hold মুছে যায়
- `min_percent`: ন্যূনতম পরিশোধে hold থাকে কিন্তু `deferred_until = আজ + reactivate.partial_defer_days` (ডিফল্ট ৭) → কার্যকর স্তর full
- `any`: যেকোনো পেমেন্টে, একইভাবে deferral
(deferral না দিলে overdue > ০ থাকায় পরের রানেই আবার restricted হতো: ফ্ল্যাপিং। deferral শেষে বকেয়া থাকলে ladder আবার ধাপ ১ থেকে, `stage_since` নতুন।)
`reactivate.fee_minor` থাকলে ফি চালুর শর্তের অংশ, আর পেমেন্টের আগেই কাস্টমারকে মোট দেখানো হয় (পোর্টাল, walled garden, SMS)।

**উদাহরণ ২ (একাধিক hold):** কাস্টমার overdue (`billing_overdue`) এবং স্টাফ `manual_admin` ব্লক (অপব্যবহার)। সে বকেয়া শোধ করল → `billing_overdue` মুক্ত, `manual_admin` থেকে গেল → level disabled-ই থাকে। UI ও SMS: "পেমেন্ট গৃহীত। সংযোগ প্রশাসনিক কারণে বন্ধ।"

**উদাহরণ ৩ (নরম থেকে পূর্ণ):** `restricted` অবস্থায় কাস্টমার বকেয়ার ৫০% দিল, `required_paid = min_percent (৫০)` → hold-এ `deferred_until` = আজ + ৭ দিন → full। ৭ দিনের মধ্যে বাকিটা দিলে hold মুক্ত; না দিলে ৮ম দিনের রানে আবার restricted।

## ৮. Walled Garden (restricted স্তর)
লক্ষ্য: কাস্টমার ইন্টারনেট পায় না কিন্তু **পেমেন্ট করতে পারে ও কী হয়েছে জানে**।
উপাদান (রাউটার-নির্ভর বাস্তবায়ন, driver-এ):
1. **Restricted profile/pool:** আলাদা IP pool/address-list, সীমিত ব্যান্ডউইথ।
2. **Allowlist:** আমাদের পোর্টাল/পেমেন্ট পেজ, gateway ডোমেইন (`network.walled_garden.allow`), DNS।
3. **রিডাইরেক্ট:** অন্য HTTP ট্রাফিক পোর্টালের "বিল দিন" পেজে।
4. **HTTPS সীমাবদ্ধতা:** HTTPS সাইট রিডাইরেক্ট করলে ব্রাউজার সার্টিফিকেট সতর্কতা দেখায়। তাই শুধু রিডাইরেক্টের ওপর ভরসা নয়: (ক) অপারেটিং সিস্টেমের connectivity-check ঠিকানা ধরে captive-portal পপআপ চালানো (সম্ভব হলে), (খ) SMS-এ সরাসরি পেমেন্ট লিংক, (গ) পোর্টাল/অ্যাপ।
5. **পেজের বিষয়বস্তু:** কারণ (বকেয়া/মেয়াদ শেষ), পরিমাণ (পুনঃসংযোগ ফি থাকলে সহ), [এখনই পরিশোধ] (bKash/Nagad), "আমি পেমেন্ট করেছি" ফর্ম, সাপোর্ট নম্বর, ভাষা বাংলা/ইংরেজি।
5a. **কাস্টমার চেনা (NAT সমস্যা):** পেজ আমাদের ক্লাউডে। বেশিরভাগ ছোট ISP প্রাইভেট IP + NAT ব্যবহার করে, তাই আমাদের সার্ভার কাস্টমারের IP নয়, ISP-র পাবলিক NAT IP দেখে; শুধু উৎস-IP দিয়ে কাস্টমার চেনা যায় না। ক্রম:
   (ক) রাউটার-সাইড রিডাইরেক্টে স্বাক্ষরিত টোকেন (router + username, স্বল্পমেয়াদি) যেখানে driver পারে;
   (খ) উৎস-IP সরাসরি কাস্টমারের (পাবলিক IP ISP বা VPN-পথে আসা ট্রাফিক) হলে সেশন থেকে;
   (গ) নইলে কাস্টমার ID/ফোন + OTP;
   আর SMS-এ পাঠানো ব্যক্তিগত পেমেন্ট লিংকই প্রধান পথ হিসেবে ধরা।
6. পেমেন্ট শেষে পেজ বলবে "লাইন ১–২ মিনিটে চালু হবে; না হলে রাউটার রিস্টার্ট দিন"।
> এই অংশের কার্যকারিতা CPE (কাস্টমারের রাউটার) ও ব্রাউজারভেদে ভিন্ন হয়; পাইলটে বাস্তব ডিভাইসে পরীক্ষা জরুরি।

## ৯. হাতে-করা অ্যাকশন ও বিশেষ অবস্থা
### ম্যানুয়াল
- **Block/Unblock** (hold `manual_admin`): কারণ বাধ্যতামূলক, স্তর বাছা, অপশনাল মেয়াদ, রোল-নিয়ন্ত্রিত (`customers.suspend`), audit।
- **Promise-to-pay:** `billing_*` hold-এর স্তর সাময়িক নামিয়ে/স্থগিত রাখে (hold থাকে কিন্তু `deferred_until` দিয়ে কার্যকর স্তর full)। মেয়াদ শেষে স্বয়ংক্রিয় ফিরে আসে।
- **Force sync:** রাউটারের অবস্থা desired-এর সাথে জোর করে মেলানো।
### Pause (customer_pause)
বাইরে যাচ্ছে বলে সংযোগ সাময়িক বন্ধ। `pause.max_days`, `pause.fee_minor`, `pause.extend_validity` (recharge মডেলে বিরতির দিন মেয়াদে যোগ কি না)। ইনভয়েস মডেলে `pause.billing` (ডিফল্ট `skip`: বিরতির দিন বিল নয়, ফেরার পরে prorate)।
### Terminate
- বহু দিন disabled → প্রার্থী তালিকা → **মানুষের নিশ্চিতকরণ** (ডিফল্ট)।
- কাজ: secret মুছা বা আর্কাইভ, IP মুক্ত, ONU unassign, চূড়ান্ত বিল/ডিপোজিট নিষ্পত্তি, ইনভেন্টরি ফেরত টাস্ক, কাস্টমার `left`।
- `reinstate` সময়সীমা (`terminate.reinstate_days`): নতুন সংযোগ নয়, পুরোনোটি পুনরুদ্ধার।
### SaaS বিষয়ক নিষেধ
ISP-র SaaS সাবস্ক্রিপশন বকেয়া হলে **কোনো end-customer hold তৈরি হয় না** (লক করা নিয়ম)। Read-only মোডেও **টাকা-প্রবেশ ও reactivation সবসময় খোলা** (পেমেন্ট নেওয়া, ম্যাচ, claim, রিচার্জ, লাইন চালু; 09 ডক §৩ নিয়ম ৯); নইলে কাউন্টারে টাকা দেওয়া কাস্টমার রেকর্ড না হয়ে রাতের রানে কাটা যেত, যা "লাইন কাটবে না" নীতির পরোক্ষ লঙ্ঘন। স্বাভাবিক বিলিং-suspend চলতে থাকে, কারণ টাকা নেওয়ার পথ খোলা। Tenant `terminated` হলে আমরা কমান্ড পাঠানো বন্ধ করি (লাইন যেমন আছে তেমনই), ডেটা এক্সপোর্টের সময় দিই।
### প্ল্যাটফর্ম ডাউন (fail-open)
আমাদের প্ল্যাটফর্ম, queue বা রাউটার-tunnel ডাউন থাকলে নতুন suspend হয় না, রাউটার যেমন আছে তেমন চলে (09 ডক §৩ নিয়ম ১০)। ফিরে এলে মুলতুবি reactivation আগে (network-high), তারপর বাকিটা।
### Reseller কেন্দ্রিক
`reseller_funds` hold, নীতি `reseller.low_balance_action`:
- `warn` (কোনো hold নয়), `block_new` (নতুন activation/রিচার্জ আটকায়, বিদ্যমান চলে), `suspend_customers` (সব কাস্টমারে hold)।
`suspend_customers` ভয়ানক; তাই blast-radius ও অনুমোদন-ধাপ মানতে হয়, আর ডিফল্ট `block_new`।

## ১০. কাস্টমার ও স্টাফ অভিজ্ঞতা
**কাস্টমার SMS (টেমপ্লেট কী):** `pre_restrict_warning`, `restricted`, `disabled`, `reactivated`, `partial_restore`, `blocked_other_reason`।
**স্টাফ UI (কাস্টমার ডিটেইল):**
- **"কেন সীমিত"**: হলুদ/লাল reason chips (বকেয়া ৳৮০০, মেয়াদ শেষ ১৫ জানু, ম্যানুয়াল ব্লক: অপব্যবহার)।
- **"পরে কী ঘটবে"** টাইমলাইন: "২৫ জানুয়ারি ১০:০০ সংযোগ বন্ধ হবে"।
- **sync ব্যাজ:** `in_sync / pending / failed`।
- অ্যাকশন: [রিচার্জ/পেমেন্ট], [Promise], [ব্লক/আনব্লক], [Force sync]।
- তালিকায় ফিল্টার: Restricted, Disabled, Sync Failed, "আজ রাতে সীমিত হবে"।
**ড্যাশবোর্ড "আপনার করণীয়":** held ব্যাচ অনুমোদন, sync failed, reactivation অপেক্ষমাণ, ingestion অস্বাস্থ্যকর সতর্কতা।

## ১১. ডেটা মডেল পরিবর্তন
**connections** (08 ডকে আপডেট হয়েছে):
- `status`: `pending, active, paused, terminated` (জীবনচক্র)
- `service_level` (desired): `full|restricted|disabled`, `actual_level`, `actual_level_at`
- `state_version` int, `sync_status` (`in_sync|pending|failed|unknown`), `suspend_stage` tinyint, `stage_since` datetime
**connection_holds:** connection_id, reason_code, level, source (`system|user|reseller`), set_at, set_by, expires_at, deferred_until (promise ও আংশিক-পেমেন্ট বিরতি), note, cleared_at, cleared_by, meta json। সক্রিয়ের জন্য unique `(connection_id, reason_code)` (cleared_at IS NULL, generated column)। আলাদা `grace_until` কলাম নেই।
**suspension_exemptions:** connection/customer, reason, expires_at (বাধ্যতামূলক), created_by, approved_by, revoked_at (08 ডক)।
**reconcile_findings:** drift/external_change/unknown_secret ইত্যাদি, নেওয়া ব্যবস্থা (08 ডক)।
**network_commands**-এ বাড়তি: `state_version`, `target_level`, `sequence_no`, `priority`, `superseded_at`।
**suspension_runs:** run_key unique, kind (`due|expiry`), status (`running|completed|held_for_approval|approved|canceled`), candidates, executed, skipped_by_guard json, preview json, approved_by, started/finished।
**connection_events:** `type` যোগ: `hold_added`, `hold_removed`, `level_changed`, `command_superseded`, `drift_detected`, `external_change`।

## ১২. কনফিগারেশন (নতুন, 09 ডকে যোগ হয়েছে)
`suspend.escalation` (ladder-এর একমাত্র উৎস), `suspend.terminate_notice_days`, `suspend.max_per_run`, `suspend.blast_radius.mode` / `.tolerance_percent`, `suspend.max_batch_percent`, `suspend.preview_notify`, `suspend.pause_when_ingestion_unhealthy`, `suspend.ingestion_gate.scope` / `.max_pause_hours`, `suspend.skip_if_unmatched_candidate`, `suspend.unmatched_skip.max_runs`, `suspend.require_warning_sent`, `suspend.pause_during_outage`, `suspend.mode` (`enforce|notify_only`), `network.verify_after_apply`, `network.reconcile.on_external_change` (ডিফল্ট `revert`), `network.reconcile.unknown_secret`, `network.reconcile.report_to`, `reactivate.priority`, `reactivate.partial_defer_days`, `pause.max_days`, `pause.fee_minor`, `pause.extend_validity`, `pause.billing`, `terminate.auto`, `terminate.reinstate_days`। (আগের `suspend.escalate_after_days`, `suspend.require_approval_above`, `expire.delete_after_days` বাদ/একত্রিত।)

## ১৩. ইভেন্ট
`HoldAdded`, `HoldRemoved`, `ServiceLevelChanged`, `SuspensionRunHeld`, `SuspensionRunApproved`, `CommandSuperseded`, `ReactivationFailed` (উচ্চ অগ্রাধিকার), `DriftDetected`, `ExternalChangeDetected`, `ExternalChangeReverted`, `UnknownSecretDetected`, `IngestionGateEscalated`, `TerminateCandidateListed`।

## ১৪. Edge Case
- পেমেন্ট ঠিক নির্ধারিত জবের মধ্যে (race): লক ও version দিয়ে সমাধান (উদাহরণ ১)।
- জব দুইবার চলল: `svc:{conn}:{version}:{step}` ও hold unique; দ্বিতীয়বার no-op।
- জব মাঝপথে ক্র্যাশ: যতটুকু হয়েছে তা commit; বাকি পরের রানে (idempotent)।
- Router বদল/সংযোগ স্থানান্তর suspended অবস্থায়: নতুন router-এ পুরো desired level প্রয়োগ।
- প্যাকেজ বদল restricted অবস্থায়: মূল profile আপডেট, restricted profile অপরিবর্তিত; full হলে নতুন profile।
- কাস্টমার নিজে PPPoE ক্রেডেনশিয়াল শেয়ার করে অন্য ডিভাইস: একাধিক সেশন; সেশন-সংখ্যা নীতি (ভবিষ্যৎ)।
- রাউটারে secret নেই (মুছে গেছে): reconcile `missing_secret` → full হলে পুনঃতৈরি, অন্যথায় অ্যালার্ট।
- দীর্ঘ router ডাউন: DB-র desired ঠিক থাকে; ফিরলে sync; তবে "ডাউনের সময় কাস্টমার বকেয়ায় থেকেও চালু" গ্রহণযোগ্য (কম ক্ষতি)।
- ছুটির মাঝে বড় ব্যাচ জমে সোমবার: blast-radius অনুমোদন।
- টাইমজোন/DST নেই (বাংলাদেশ); কিন্তু সব সময় tenant টাইমজোনে `next_change_at`।
- বকেয়া ছাড়ের (discount/credit note) পরে overdue = ০: `reevaluate` ট্রিগার (`InvoiceAdjusted`)।
- একই কাস্টমারের দুই সংযোগ: প্রতিটির hold আলাদা (consolidated ইনভয়েসে বকেয়া থাকলে overdue-র বন্টন নীতি: যে সংযোগের আইটেম overdue, সেটিই; কাস্টমার-স্তরের hold নয়, যদি `suspend.scope = customer` না হয়)।
- `suspend.scope` (`connection` | `customer`): ডিফল্ট `connection`।
- স্টাফ Winbox থেকে hold থাকা সংযোগ enable করল: পরের reconcile-এ `external_change` → `revert` + owner রিপোর্ট।
- রাউটারে সিস্টেমের বাইরে নতুন PPPoE secret: `unknown_secret` → owner রিপোর্ট।
- forwarder দুই দিন বন্ধ: শুধু ঐ নম্বরের পেমেন্টকারীরা বাদ, ৪৮ ঘণ্টা পরে owner-এর সিদ্ধান্ত।
- SMS ক্রেডিট শূন্য: সতর্ক SMS যায়নি → সর্বোচ্চ ২ রান বাদ, owner অ্যালার্ট।
- আংশিক পেমেন্ট (`min_percent`): ৭ দিনের deferral, তারপর বকেয়া থাকলে আবার ধাপ ১।
- SaaS read-only: কাউন্টার পেমেন্ট নেওয়া যায় ও reactivation চলে।

## ১৫. টেস্ট ম্যাট্রিক্স
| গ্রুপ | কেস |
|---|---|
| Resolver (unit) | hold সংমিশ্রণের পূর্ণ তালিকা (২^n); স্তর max; migration_hold NO_OP; pending/terminated |
| Ladder | সময় ধাপে ধাপে (grace, ১, ২, ৩) × তিন billing type; `suspend.action` তিন শর্টকাট |
| Race | suspend কিউ + পেমেন্ট (version supersede); পরপর দুটো ঘটনা; কমান্ড দুইবার |
| Reactivation | `full/min_percent/any`; অন্য hold থাকলে; রিচার্জ ও ইনভয়েস উভয় পথ |
| Guard | blast-radius (baseline ও fixed, ইতিহাসহীন প্রথম সাইকেল, সংখ্যা); ingestion-health গেট (per-number পরিধি, ৪৮ ঘণ্টা সীমা ও এসকেলেশন); unmatched-candidate (সর্বোচ্চ ২ রান); exemption (মেয়াদোত্তীর্ণ, অনুমতিহীন চেষ্টা); সতর্ক-SMS গার্ড; ছুটি; outage |
| Reactivation (আংশিক) | `min_percent`/`any`-এ deferral, deferral শেষে ladder পুনরারম্ভ; ফ্ল্যাপিং নেই |
| Read-only/fail-open | SaaS read-only-তে পেমেন্ট ও reactivation চলে; প্ল্যাটফর্ম/tunnel ডাউনে নতুন suspend নেই |
| Walled garden | NAT-এর পেছনে কাস্টমার চেনা: টোকেন, পাবলিক IP, OTP fallback |
| Network (fake driver) | রাউটার ডাউন, আংশিক ব্যর্থ, যাচাই ব্যর্থ, রাউটার ফেরা; reactivation priority |
| Reconcile | আমাদের drift বনাম বাহ্যিক পরিবর্তন আলাদা করা; external change তিন নীতি (ডিফল্ট revert); missing_secret; unknown_secret; owner রিপোর্ট |
| Shadow | `write_owner=legacy` router-এ কোনো কমান্ড যায় না |
| Idempotency | জব ২ বার; মাঝপথে ক্র্যাশ |
| Audit | প্রতি স্তর-বদলে event ও কারণ |
| Property-based | যেকোনো ঘটনা-ক্রমের পর `desired_level = resolve(holds)`; কোনো সক্রিয় hold ছাড়া `full`; sync শেষে `actual = desired` |
| Load | ১০,০০০ সংযোগের রাতের জব ও কমান্ড কিউ নিষ্কাশন সময় |

## ১৬. বাস্তবায়ন ক্রম
1. `ServiceStateResolver` (বিশুদ্ধ) + `connection_holds` + টেস্ট (প্রথমে, রাউটার ছাড়া)।
2. `ConnectionStateService::reevaluate` + outbox + version।
3. Phase 3 নেটওয়ার্ক স্তরের command executor, supersession, priority, verify।
4. Nightly sweep + guard (blast-radius, ingestion gate, preview)।
5. Walled garden (MikroTik driver) ও পোর্টালের restricted পেজ।
6. Reconciliation + external-change নীতি।
7. UI (reason chips, timeline, sync badge) ও SMS টেমপ্লেট।
8. Pause, terminate ফ্লো, reseller নীতি।

## ১৭. খোলা প্রশ্ন
1. Ladder ডিফল্ট কী: restricted ১ম ধাপে, ৭ দিন পরে disabled, নাকি আপনার বাজারে সরাসরি disabled প্রচলিত?
2. Walled garden কি সব ISP-র জন্য চাই, নাকি ছোট ISP-র জন্য সরাসরি disable যথেষ্ট? (CPE/ব্রাউজার ও NAT সীমাবদ্ধতা প্রযোজ্য, §৮)
3. ~~Blast-radius ডিফল্ট ১০%~~ → সিদ্ধান্ত: baseline-ভিত্তিক (±৩০%), ইতিহাস না থাকলে ১০%। পাইলট ডেটা দেখে tolerance ঠিক করুন।
4. Terminate কি কখনো স্বয়ংক্রিয় হবে, নাকি সবসময় মানুষের নিশ্চিতকরণে?
5. `suspend.scope`: একাধিক সংযোগের কাস্টমারে এক সংযোগের বকেয়ায় সব সংযোগ কাটা (customer) নাকি শুধু সংশ্লিষ্টটি (connection)?
6. ~~Pause-এর সময় বিলিং~~ → সিদ্ধান্ত: `pause.billing = skip` (ইনভয়েস মডেল), recharge-এ `pause.extend_validity`।
7. suspend জবের সময় ১০:০০ (অফিস সময়) আপনার পাইলট ISP-র কাছে গ্রহণযোগ্য কি? (রাতে কাটা কম ট্রাফিকে হয়, কিন্তু ভুল হলে কেউ জেগে নেই) যাচাইয়ের পদ্ধতি, মাপকাঠি ও সিদ্ধান্ত নিয়ম: [15-decision-pack.md](15-decision-pack.md) §ঘ।
