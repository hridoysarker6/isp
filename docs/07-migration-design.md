# Migration ডিজাইন

লক্ষ্য: পুরোনো সফটওয়্যার থেকে ISP-কে **লাইন না কেটে, ডেটা না হারিয়ে, প্রমাণসহ** আমাদের সিস্টেমে আনা। প্রেক্ষাপট: [06-switching-strategy.md](06-switching-strategy.md)

## ১. নীতি
1. **আগে পড়া, পরে লেখা।** শুরুতে রাউটারে কিছুই লেখা হবে না।
2. **Idempotent।** একই import বারবার চালালে ডুপ্লিকেট হবে না (legacy_id দিয়ে upsert)।
3. **Dry-run আগে।** কমিট করার আগে প্রতিটা রেকর্ডের ফল (নতুন/আপডেট/ত্রুটি) দেখানো।
4. **প্রমাণযোগ্য।** কাস্টমার সংখ্যা, বকেয়ার যোগফল, অনলাইন সংখ্যা মিলিয়ে রিপোর্ট।
5. **ফেরত যাওয়া যায়।** Batch-স্তরে undo, আর cutover-এর আগে router snapshot।
6. **একসাথে দুই সিস্টেম রাউটারে লিখবে না।** যেকোনো সময় রাউটারের "লেখার মালিক" একজনই।
7. **Shadow মানে কোনো বাহ্যিক side-effect নয়।** শুধু রাউটার-লেখা নয়: SMS, gateway intent, কাস্টমার-দৃশ্য ইনভয়েস/রিমাইন্ডারও simulate হয় (tenant `operating_mode = shadow`)। নইলে কাস্টমার legacy ও আমাদের দুই জায়গা থেকে বিল/SMS পেত।
8. **আর্থিক cutover এক তারিখে, পুরো tenant।** বিলিং, পেমেন্ট গ্রহণ, SMS একটি cut-off মুহূর্তে আমাদের কাছে আসে; শুধু **রাউটারে লেখার মালিকানা** ধাপে ধাপে (wave)। আংশিক আর্থিক cutover মানে একই bKash নম্বরের টাকা দুই সিস্টেমে যাওয়া, ডাবল বা মিস নিশ্চিত।
9. **Opening balance ledger-এ শুধু cut-off-এ।** তার আগে (IMPORTED/SHADOW) বকেয়া/advance শুধু staging-এ (`migration_balances`), কারণ append-only ledger-এ undo বা delta-সংশোধন মানে অন্তহীন adjustment journal।

## ২. সোর্স ধরন
| সোর্স | কীভাবে | মন্তব্য |
|---|---|---|
| Excel/CSV | আপলোড + কলাম ম্যাপিং | সবচেয়ে সাধারণ, প্রথমে এটাই |
| MikroTik (read-only) | RouterOS API, আলাদা read-only ইউজার | PPPoE secret, profile, queue, pool, active session |
| পুরোনো সফটওয়্যারের এক্সপোর্ট | CSV/SQL dump → **source adapter** | প্রতি সফটওয়্যারের জন্য একটি adapter (Plugin) |
| ম্যানুয়াল | UI-তে এন্ট্রি | ছোট সংশোধনের জন্য |

> MikroTik থেকে PPPoE পাসওয়ার্ড পড়তে সাধারণত `sensitive` পলিসি লাগে (RouterOS সংস্করণ যাচাই করুন)। পাসওয়ার্ড এনক্রিপ্টেড রাখুন, আর ইউজারকে `write` পলিসি দেবেন না।

## ৩. পাইপলাইন
```
Extract -> Stage -> Normalize -> Map -> Validate -> Dry-run -> Commit -> Reconcile
```
1. **Extract:** ফাইল/রাউটার থেকে raw ডেটা।
2. **Stage:** raw ডেটা staging টেবিলে JSON হিসেবে (মূল ডেটা অপরিবর্তিত থাকে)।
3. **Normalize:** ফোন, তারিখ, টাকা, বাংলা অক্ষর/সংখ্যা ঠিক করা।
4. **Map:** প্যাকেজ, এলাকা/POP, রাউটার, রিসেলার, স্ট্যাটাস মেলানো (ইউজারের নিশ্চিতকরণ সহ)।
5. **Validate:** নিয়মের তালিকা (পরে), ত্রুটি রিপোর্ট।
6. **Dry-run:** কোনো ডেটা লেখা না করে ফল।
7. **Commit:** transaction-এ chunk করে লেখা, প্রতিটি রেকর্ডে `legacy_id` লিংক।
8. **Reconcile:** মিলানো রিপোর্ট।

সব ধাপ queue-ভিত্তিক job (`migration` queue), chunk ৫০০ রেকর্ড, রিজিউমযোগ্য।

## ৪. ডেটা মডেল (tenant DB)
| টেবিল | কাজ |
|---|---|
| `migration_batches` | একটি import রান: সোর্স, ধরন, অবস্থা, checksum, কে চালিয়েছে |
| `migration_rows` | raw JSON, entity টাইপ, অবস্থা (pending/mapped/error/committed), ত্রুটি |
| `migration_mappings` | ম্যাপিং নিয়ম (সোর্স মান -> নতুন ID), পুনঃব্যবহারযোগ্য |
| `migration_links` | (source_system, entity, legacy_id) -> new_id, **unique** |
| `migration_reports` | validation/reconcile ফলাফল স্ন্যাপশট |
| `migration_balances` | IMPORTED/SHADOW পর্যায়ের বকেয়া/advance (customer, amount, source batch); cut-off-এ ledger-এ opening balance হয় |
| `router_snapshots` (08 ডকের নাম) | cutover-এর আগের router config |
| `shadow_command_log` (08 ডকের নাম) | shadow mode-এ "যে কমান্ড চালাতো" তার লগ; SMS-এর জন্য `sms_messages.status = simulated` |

## ৫. Entity ও ক্রম
1. Branch/Zone/POP
2. প্যাকেজ
3. রাউটার (credential সহ, read-only আগে)
4. রিসেলার ও তাদের wallet
5. কাস্টমার (প্রোফাইল, KYC)
6. কানেকশন (PPPoE username, profile, IP, MAC, ONU)
7. **Opening balance** (বকেয়া/advance)
8. পেমেন্ট ইতিহাস (ঐচ্ছিক, archive)
9. Complain ইতিহাস, স্টাফ, ইনভেন্টরি, SMS টেমপ্লেট (ঐচ্ছিক)

### বিলিং ডেটা কীভাবে আনব
- পুরোনো সব ইনভয়েস **live ledger-এ ঢোকানো হবে না**। কাস্টমার প্রতি একটি `opening_balance` ledger এন্ট্রি (বকেয়া হলে debit, advance হলে credit), batch ID সহ, **শুধু আর্থিক cut-off-এ** (T0)। তার আগে import ও delta sync শুধু `migration_balances` হালনাগাদ করে; dry-run/reconcile রিপোর্ট সেখান থেকেই।
- পুরোনো ইনভয়েস/পেমেন্ট ইতিহাস চাইলে **archive (read-only)** টেবিলে, যা ব্যালান্সে প্রভাব ফেলে না।
- কারণ: ledger append-only ও আমাদের বিলিং নিয়মের সাথে মেলে না এমন পুরোনো ডেটা ঢুকালে হিসাব ভাঙে।
- Cutover তারিখে একটি "cut-off date" নির্ধারণ; তার আগের লেনদেন legacy, পরের সব নতুন সিস্টেমে।

## ৬. Normalize ও Mapping নিয়ম
- **ফোন:** `+8801XXXXXXXXX`/`8801…`/`01…` -> `01XXXXXXXXX`। ১১ ডিজিট না হলে সতর্কতা। একাধিক নম্বর থাকলে প্রাথমিক/বিকল্প।
- **বাংলা সংখ্যা** (০–৯) -> ইংরেজি সংখ্যা।
- **তারিখ:** `dd/mm/yyyy`, `dd-mm-yyyy`, Excel serial; অস্পষ্ট হলে ইউজারকে ফরম্যাট বাছতে দেওয়া।
- **টাকা:** কমা, `৳`, `Tk` বাদ; দশমিক ২ ঘর।
- **এনকোডিং:** UTF-8 আশা করা হয়; পুরোনো Bijoy/ANSI বাংলা (ভাঙা অক্ষর) শনাক্ত করলে সতর্কতা ও রূপান্তর প্রস্তাব।
- **স্ট্যাটাস ম্যাপ:** (Active, Inactive, Disabled, Left, Pending…) -> আমাদের lifecycle, ইউজার-নিশ্চিত টেবিল।
- **প্যাকেজ ম্যাপ:** নাম/গতি/দাম মিলিয়ে স্বয়ংক্রিয় সাজেশন; না মিললে "নতুন প্যাকেজ তৈরি করুন"।
- **ডুপ্লিকেট:** PPPoE username tenant-wide unique (08 ডক); legacy-তে একই username দুই রাউটারে থাকলে কাস্টমারের CPE না বদলে চালাতে `username_scope = router_id` ব্যতিক্রম, আর "RADIUS-পূর্ব সংশোধন" তালিকায়। একই ফোন + নাম সন্দেহজনক হিসেবে চিহ্নিত (স্বয়ংক্রিয় মার্জ নয়, ইউজার সিদ্ধান্ত)।
- **Reseller আন্বয়:** কাস্টমার-রিসেলার সম্পর্ক ও wallet ব্যালান্স আলাদা যাচাই।

## ৭. Validation তালিকা
**Error (commit আটকায়):** username খালি/ডুপ্লিকেট, প্যাকেজ অম্যাপড, ফোন ফরম্যাট ভুল (নীতি অনুযায়ী), ঋণাত্মক দাম।
**Warning (পর্যালোচনা):** কাস্টমার আছে কিন্তু রাউটারে secret নেই; রাউটারে secret আছে কিন্তু কাস্টমার নেই (orphan); একই IP দুজনের; profile ও প্যাকেজ গতি মেলে না; দীর্ঘদিন অফলাইন কিন্তু Active; KYC অনুপস্থিত।

## ৮. Reconcile রিপোর্ট
| মাপ | সোর্স | নতুন সিস্টেম | ফল |
|---|---|---|---|
| মোট কাস্টমার | | | ✓/✗ |
| Active কাস্টমার | | | |
| মোট বকেয়া (৳) | | | |
| Advance/wallet (৳) | | | |
| রাউটারে secret সংখ্যা | | | |
| বর্তমান অনলাইন | | | |
| প্যাকেজ-ওয়াইজ ইউজার | | | |
| রিসেলার-ওয়াইজ ইউজার ও ব্যালান্স | | | |

অমিল থাকলে রেকর্ড-পর্যায়ের তালিকা CSV হিসেবে ডাউনলোড।

## ৯. Shadow mode
### Tenant migration অবস্থা
```
DRAFT -> IMPORTED -> SHADOW -> FINANCIAL_CUTOVER (এক মুহূর্তে পুরো tenant: opening balance, পেমেন্ট, বিলিং, SMS)
      -> NETWORK_CUTOVER (ধাপে ধাপে, প্রতি POP/router: write_owner = new) -> LIVE
      -> STABILIZING (৩০ দিন, rollback-সক্ষম) -> CLOSED
```
`operating_mode`: DRAFT–SHADOW পর্যন্ত `shadow`, FINANCIAL_CUTOVER থেকে `live`।
### প্রয়োগ
- **tenant `operating_mode = shadow`** (08 ডক `tenants`): IMPORTED/SHADOW পর্যায়ে সব বাহ্যিক side-effect বন্ধ:
  - রাউটার: `NetworkDriver`-এর সামনে `ShadowModeGuard`, **সব write কমান্ড ব্লক**, শুধু `shadow_command_log`-এ "চালাতো"। Read কমান্ড চলে।
  - SMS: outbox সারি `simulated` (পাঠানো হয় না, ক্রেডিট খরচ নেই); import-এর `CustomerCreated` ইত্যাদির welcome SMS কখনো নয়।
  - বিলিং: `GenerateInvoices`/`EvaluateDue` শুধু simulation মোডে (parity রিপোর্টের জন্য), কাস্টমার-দৃশ্য ইনভয়েস বা ledger পোস্টিং নয়।
  - পেমেন্ট: gateway intent ও SMS-forward প্রয়োগ বন্ধ (পরীক্ষার জন্য forwarder চালু থাকলে শুধু parse ও ম্যাচ-সিমুলেশন)।
- Router প্রতি `write_owner` ফ্ল্যাগ: `legacy | new`। শুধু `new` হলে লেখা চলে। নেটওয়ার্ক cutover = এই ফ্ল্যাগ বদল।
- Shadow সময়ে **incremental sync:** নতুন কাস্টমার, পেমেন্ট ও স্ট্যাটাস বদল legacy থেকে আবার টানা (upsert, শুধু staging ও `migration_balances`-এ), যাতে ডেটা সাম্প্রতিক থাকে। বাস্তবতা: বেশির ভাগ legacy সফটওয়্যার API দেয় না, তাই delta মানে বারবার Excel এক্সপোর্ট-আপলোড; এই ম্যানুয়াল শ্রম shadow-পরিকল্পনায় (২–৪ সপ্তাহ) ধরুন। রাউটার থেকে secret/status সরাসরি পড়া (read-only) **প্রধান delta উৎস**, Excel শুধু আর্থিক অংশের জন্য।

### Shadow থেকে যা শেখা যায় (সবচেয়ে মূল্যবান)
1. **Billing parity:** আমাদের নিয়মে আজ কারা suspend হওয়ার কথা বনাম legacy আসলে কাদের disable করেছে (রাউটারে disabled secret)। অমিল = নিয়মের পার্থক্য (grace, cycle, due date)। cutover-এর আগেই এগুলো ঠিক করা যায়।
2. **Profile/গতি parity:** কাস্টমারের package গতি বনাম রাউটারের profile/queue।
3. **Orphan ও ডুপ্লিকেট চিহ্নিত** হয়ে যায়।
4. ISP নিজে দেখে "আপনার ডেটা ও সিদ্ধান্ত মিলছে", এটাই বিশ্বাস গড়ে।

## ১০. Cutover রানবুক
**T-7 দিন:** shadow রিপোর্ট ISP-র সাথে পর্যালোচনা; অমিল সমাধান; স্টাফ প্রশিক্ষণ; SMS gateway ও পেমেন্ট গেটওয়ে কনফিগার ও পরীক্ষা।
**T-3:** cut-off তারিখ-সময় ঠিক; wave পরিকল্পনা (প্রথমে ছোট POP/রাউটার); রোলব্যাক মানদণ্ড লিখিত।
**T-1:** পূর্ণ router config export (`router_snapshots`); legacy-র নিজস্ব auto-suspend স্ক্রিপ্ট/scheduler খোঁজা ও তালিকা (RouterOS scheduler/script/netwatch); সব রাউটারে VPN tunnel ও API user প্রস্তুত ও পরীক্ষিত (03 ডক)।
**T0-ক: আর্থিক cutover (একবার, পুরো tenant; কম লেনদেনের সময়, আমাদের টিম উপস্থিত):**
1. Legacy-তে নতুন পেমেন্ট/কাস্টমার এন্ট্রি **ফ্রিজ** (সংক্ষিপ্ত ফ্রিজ উইন্ডো)।
2. চূড়ান্ত delta import ও reconcile (`migration_balances` = legacy যোগফল)।
3. Cut-off মুহূর্ত লিখিত; `migration_balances` থেকে **opening balance ledger-এ** (প্রথম ও একমাত্র বার)।
4. SMS-forward ডিভাইস, gateway, SMS gateway আমাদের সিস্টেমে চালু; `operating_mode = live`। এখন থেকে সব টাকা ও বিল/SMS **শুধু আমাদের**।
5. Legacy-র auto-suspend/script **সব রাউটারে বন্ধ**, এমনকি যেগুলো এখনো legacy-লেখা-মালিক। কারণ legacy আর পেমেন্ট জানে না; চালু থাকলে টাকা দেওয়া কাস্টমার কাটবে।
**T0-খ: নেটওয়ার্ক cutover (wave-এ):**
6. প্রথম wave-র router: `write_owner = new`।
7. পরীক্ষা: একজন টেস্ট কাস্টমার suspend → reactivate; পেমেন্ট এন্ট্রি; session দৃশ্যমান।
8. Reconcile আবার; সব সবুজ হলে পরের wave।
9. যে রাউটার এখনো legacy-মালিক: আমাদের সিস্টেম কাটা/চালুর সিদ্ধান্ত নেয়, কিন্তু কমান্ড রাউটারে যায় না; **reactivation তালিকা** স্টাফ হাতে প্রয়োগ করে (জরুরি), নতুন suspend সাধারণত স্থগিত (fail-open)। তাই wave-কাল ছোট রাখুন (লক্ষ্য ≤ ৭ দিন)।
**T+1 থেকে T+7:** প্রতিদিন সকালে health চেক; অমিল রিপোর্ট।
**T+30:** STABILIZING শেষ, legacy বন্ধ করার সুপারিশ।

### Go/No-Go মানদণ্ড
- Reconcile সব সবুজ বা ব্যাখ্যাত অমিল।
- Billing parity অমিল ≤ সম্মত সীমা (ISP-র সাথে লিখিত)।
- Router snapshot ও rollback স্ক্রিপ্ট পরীক্ষিত।
- পেমেন্ট ও SMS টেস্ট সফল।

## ১১. Rollback
| পর্যায় | কী করা হয় |
|---|---|
| IMPORT/SHADOW | Batch undo: `migration_links` অনুসারে ওই batch-এর staging ও non-ledger রেকর্ড মুছে ফেলা (শুধু যেগুলো আর বদলায়নি)। এ পর্যায়ে ledger-এ কিছুই নেই (opening balance cut-off-এ), তাই মোছা নিরাপদ। রাউটারে কোনো প্রভাব নেই |
| NETWORK_CUTOVER চলাকালীন | `write_owner = legacy` ফেরত; আমাদের চালানো কমান্ডের উল্টো কমান্ড (`command log` থেকে) বা snapshot থেকে পুনরুদ্ধার। আর্থিক অংশ আমাদের কাছেই থাকে |
| FINANCIAL_CUTOVER-এর পরে, LIVE/STABILIZING | লেখার মালিকানা legacy-তে ফেরত; ledger-এ কিছু মোছা হয় না: opening balance ও পরবর্তী লেনদেন **reversal journal**-এ উল্টানো (audit থাকে); cutover-পরবর্তী পেমেন্ট ও নতুন কাস্টমার CSV হিসেবে এক্সপোর্ট করে legacy-তে ম্যানুয়াল ওঠানো; `operating_mode = shadow`; ISP-কে স্পষ্ট জানানো |

লক্ষ্য: rollback শূন্য। কিন্তু ব্যবস্থা থাকা বিশ্বাসের অংশ।

## ১২. ওয়েব UI: Migration Wizard
1. **সোর্স বাছুন:** Excel / MikroTik / পুরোনো সফটওয়্যার।
2. **আপলোড/কানেক্ট:** ফাইল বা read-only router credential, সংযোগ পরীক্ষা।
3. **কলাম ম্যাপিং:** সোর্স কলাম -> আমাদের ফিল্ড (স্বয়ংক্রিয় সাজেশন, প্রিভিউ ৫ সারি)।
4. **মান ম্যাপিং:** প্যাকেজ, এলাকা, স্ট্যাটাস, রিসেলার।
5. **Dry-run ফল:** নতুন/আপডেট/ত্রুটি/সতর্কতা সংখ্যা, ত্রুটি CSV ডাউনলোড।
6. **সংশোধন ও পুনরায় চালানো।**
7. **Commit** (নিশ্চিতকরণ: সংখ্যা দেখিয়ে)।
8. **Reconcile রিপোর্ট ও শেয়ারযোগ্য PDF।**
9. **Shadow mode চালু ও তুলনা ড্যাশবোর্ড।**
10. **Cutover চেকলিস্ট ও wave ম্যানেজার।**

## ১৩. নিরাপত্তা ও গোপনীয়তা
- Router credential ও PPPoE পাসওয়ার্ড এনক্রিপ্টেড; read-only ইউজার ব্যবহারে উৎসাহ।
- NID/ছবি এনক্রিপ্টেড স্টোরেজ; staging raw ডেটা migration শেষে N দিন পর মুছে ফেলা (নীতি ISP-কে জানানো)।
- আপলোড ফাইল ভাইরাস/ফরম্যাট যাচাই, আকার সীমা; CSV injection (`=`, `+`, `@` দিয়ে শুরু) থেকে সুরক্ষা।
- সব migration অ্যাকশন audit log-এ; কেবল Owner/Migration রোল চালাতে পারবে।

## ১৪. Edge Case
- একই কাস্টমারের একাধিক PPPoE (আমাদের multiple connections-এ ম্যাপ)।
- Static IP/MAC bind আছে।
- রাউটারে secret disabled কিন্তু legacy-তে Active (বা উল্টো)।
- একই username দুই রাউটারে।
- Reseller-এর কাস্টমার ও wallet legacy-তে অমিল।
- Advance পেমেন্ট ও নেগেটিভ বকেয়া।
- মাসের মাঝে cutover: আংশিক সাইকেলের বিল কে করবে (cut-off নিয়ম: cut-off-এর আগের period legacy-র, যা legacy ইনভয়েস করেছে তা opening balance-এ; পরের period আমাদের)।
- Wave চলাকালীন legacy-মালিক রাউটারের কাস্টমার টাকা দিল: টাকা আমাদের সিস্টেমে (আর্থিক cutover হয়ে গেছে), reactivation তালিকা স্টাফ হাতে প্রয়োগ (T0-খ ধাপ ৯)।
- Legacy-র কাস্টম ফিল্ড/নোট (সংরক্ষণ `notes` বা `legacy_meta` JSON-এ)।
- ১০ হাজারের বেশি রেকর্ড: chunking, মেমোরি সীমা, রিজিউম।
- অনলাইন সেশন চলাকালীন profile বদল না করা (cutover-এ শুধু প্রয়োজনে)।

## ১৫. Source Adapter ডিজাইন
```php
interface LegacySourceAdapter {
    public function name(): string;                 // e.g. "bsdbd-csv"
    public function detect(UploadedFile $f): bool;  // ফরম্যাট শনাক্ত
    public function extract(MigrationBatch $b): iterable; // raw rows
    public function entityMap(): array;             // কলাম -> entity ফিল্ড (ডিফল্ট)
}
```
- প্রতি সফটওয়্যার একটি adapter; কমিউনিটি/পার্টনার নতুন adapter যোগ করতে পারে।
- Generic CSV adapter সবসময় থাকবে।

## ১৬. টেস্ট
- Unit: ফোন/তারিখ/টাকা normalize, বাংলা সংখ্যা।
- Integration: dry-run বনাম commit সমতা, idempotent পুনঃচালনা (দুইবারে সংখ্যা একই), chunk রিজিউম।
- Shadow: write-কমান্ড কখনো রাউটারে যায় না (fake driver দিয়ে প্রমাণ); কোনো SMS `sent` হয় না (শুধু `simulated`); কাস্টমার-দৃশ্য ইনভয়েস বা ledger পোস্টিং হয় না।
- Ledger: cut-off-এর আগে ledger-এ কোনো opening balance নেই; cut-off-এ opening balance যোগফল = সোর্স যোগফল; rollback-এ reversal দিয়ে শূন্য।
- আর্থিক cutover-এর পরে কোনো রাউটারে legacy auto-suspend চালু নেই (চেকলিস্ট টেস্ট)।
- Rollback: batch undo-এর পর DB আগের অবস্থায়।
- বড় ডেটাসেট (৫০ হাজার রেকর্ড) পারফরম্যান্স।

## ১৭. টাস্ক চেকলিস্ট
- [ ] Staging ও link টেবিল, batch অবস্থা মেশিন
- [ ] Generic CSV/Excel adapter + কলাম ম্যাপিং
- [ ] MikroTik read-only discovery (secret, profile, pool, active)
- [ ] Normalize ও validation নিয়ম, ত্রুটি CSV
- [ ] `migration_balances` (staging), cut-off-এ opening balance ledger এন্ট্রি, archive টেবিল
- [ ] Dry-run ও commit (chunked, idempotent)
- [ ] Reconcile রিপোর্ট ও PDF
- [ ] tenant `operating_mode`: ShadowModeGuard (রাউটার) + SMS `simulated` + বিলিং/পেমেন্ট simulation; `write_owner`; `shadow_command_log`
- [ ] আর্থিক cutover ধাপ (T0-ক) ও নেটওয়ার্ক wave (T0-খ) আলাদা, wave-কালের reactivation তালিকা
- [ ] Billing parity তুলনা
- [ ] Incremental delta sync
- [ ] Router snapshot ও rollback স্ক্রিপ্ট
- [ ] Cutover wave ম্যানেজার ও চেকলিস্ট UI
- [ ] পূর্ণ ডেটা এক্সপোর্ট
- [ ] টেস্ট স্যুট (উপরের ১৬)

## ১৮. খোলা প্রশ্ন (ইনপুট দরকার)
1. পুরোনো সফটওয়্যারগুলো কী ফরম্যাটে এক্সপোর্ট দেয়? (অন্তত ২টি আসল এক্সপোর্ট নমুনা সংগ্রহ করুন: স্ক্রিনশটের সফটওয়্যারটি সহ)।
2. বেশির ভাগ ISP-র RouterOS সংস্করণ (v6/v7), রাউটারে পাবলিক IP আছে কি না, VPN tunnel বসানো যাবে কি না (03 ডক "Router connectivity")।
3. Legacy সফটওয়্যার রাউটারে স্ক্রিপ্ট/scheduler বসায় কি না।
4. পুরোনো ইনভয়েস ইতিহাস কতদিনের archive-এ আনব?
5. Cutover-এ ISP কতটা downtime সহ্য করবে (সাধারণত শূন্য)।
