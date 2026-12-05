# Billing Engine ডিজাইন

সম্পর্কিত: [08-db-schema.md](08-db-schema.md) (টেবিল), [09-configuration.md](09-configuration.md) (নিয়ম)
> অঙ্কের উদাহরণগুলোতে VAT ৫% শুধু উদাহরণ। আসল হার tenant নির্ধারণ করবে (`tax.vat.rate_bp`)। আর্থিক পোস্টিং-এর চূড়ান্ত নকশা বাস্তবায়নের আগে একজন হিসাবরক্ষক দিয়ে দেখিয়ে নিন।

## ১. পরিধি
Billing engine যা করে: সাইকেল গণনা, ইনভয়েস তৈরি (proration, ছাড়, VAT, রাউন্ডিং), পেমেন্ট গ্রহণ ও allocation, wallet, রিসেলার wholesale/কমিশন, due/overdue নির্ধারণ, প্যাকেজ বদলের আর্থিক হিসাব, reversal/refund।
যা করে না: রাউটারে কমান্ড চালানো (Phase 5 অটোমেশন), gateway থেকে TrxID আনা/ম্যাচ (Payment ডিজাইন)। Billing শুধু **সিদ্ধান্ত নেয় ও ইভেন্ট ছাড়ে** (`InvoiceOverdue`, `PaymentCompleted`...), নেটওয়ার্ক স্তর সেগুলো শোনে।

## ২. কম্পোনেন্ট
```
PolicyResolver (SettingsResolver -> BillingPolicy, PaymentPolicy, SuspensionPolicy, ResellerPolicy)
CycleCalculator      -> সাইকেলের তারিখ
Prorator             -> আনুপাতিক গণনা
PriceCalculator      -> প্যাকেজ দাম (effective-dated), ছাড়, VAT, রাউন্ডিং
InvoiceBuilder       -> ইনভয়েস + আইটেম
InvoiceService       -> issue / void / credit note / write-off
PaymentService       -> পেমেন্ট রেকর্ড + reversal + refund
AllocationService    -> পেমেন্ট থেকে ইনভয়েস/wallet
LedgerService        -> journal তৈরি (একমাত্র লেখার পথ)
ResellerSettlementService -> wholesale, margin, wallet
DuePolicy            -> overdue / suspend / reactivate সিদ্ধান্ত
PackageChangeService -> immediate / next_cycle
BillingScheduler jobs
```
নিয়ম: Controller/Job শুধু Service ডাকে। Service সরাসরি `journal_lines`-এ লেখে না, `LedgerService` দিয়ে লেখে। সব Service `PolicyResolver` থেকে নীতি পায়।

### Money ও রাউন্ডিং
- `Money` value object: `int $minor`। float নিষিদ্ধ।
- গুণ-ভাগ একসাথে, শুধু একবার রাউন্ড:
```php
// round-half-away-from-zero, শুধু integer অঙ্ক; ঋণাত্মক মানেও (credit note, credit_unused) সমমিত
function mulDivRound(int $a, int $b, int $c): int {
    $negative = (($a < 0) xor ($b < 0) xor ($c < 0)); // বাইরের বন্ধনী জরুরি: `=` এর অগ্রাধিকার `xor`-এর চেয়ে বেশি
    [$a, $b, $c] = [abs($a), abs($b), abs($c)];
    $r = intdiv($a * $b * 2 + $c, $c * 2);
    return $negative ? -$r : $r;
}
```
(`intdiv` শূন্যের দিকে কাটে, তাই sign আলাদা না করলে ঋণাত্মক মানে ভুল রাউন্ড হয়। টেস্টে ঋণাত্মক অর্ধ-পয়সা কেস বাধ্যতামূলক।)
- লাইন-স্তরে রাউন্ড (`billing.rounding`: `nearest_1` = পূর্ণ টাকা), VAT **ইনভয়েসের করযোগ্য মোটের উপর একবার**, যাতে লাইন-ধরে ভাঙা রাউন্ডিংয়ে ভুল জমে না।
- অবশিষ্ট পয়সার অমিল ইনভয়েসের শেষ লাইনে সমন্বয় (যোগফল সবসময় ইনভয়েস মোটের সমান)।

## ৩. সাইকেল ও Period গণনা
| `billing.cycle` | Period | উদাহরণ |
|---|---|---|
| `calendar_month` | মাসের ১ থেকে শেষ দিন | ১ ডিসেম্বর – ৩১ ডিসেম্বর |
| `anniversary` | যোগদানের দিন থেকে পরের মাসের একই দিনের আগের দিন; দিন নেই এমন মাসে মাসের শেষ দিনে clamp | anchor ৩১: ৩১ জানু – ২৭ ফেব্রু, ২৮ ফেব্রু – ৩০ মার্চ, ৩১ মার্চ – ২৯ এপ্রিল |
| `custom_day` (D) | D তারিখ থেকে পরের মাসের D−১ | D=১০: ১০ ডিসে – ৯ জানু |

- **anchor দিন আলাদা সংরক্ষিত** (`connections.billing_day`), আগের period থেকে হিসাব নয়, নইলে ৩১ → ২৮ হয়ে আর ৩১-এ ফেরে না।
- সব তারিখ tenant টাইমজোনে (`Asia/Dhaka`), DATE হিসেবে। Period inclusive।

> **তৃতীয় ধরন `recharge`** (বিল নেই, পেমেন্টে মেয়াদ বাড়ে): [২০ নম্বর অংশ](#২০-recharge-validity-মডেল-বিল-নেই-পেমেন্টে-মেয়াদ-বাড়ে)। নিচের টেবিল শুধু ইনভয়েস-ভিত্তিক দুই ধরনের।

### Prepaid বনাম Postpaid (ফ্ল্যাট-রেট ধরে)
| | Prepaid | Postpaid |
|---|---|---|
| ইনভয়েস কবে | period শুরুর `invoice_generate_days_before` দিন আগে | period শেষে |
| কীসের জন্য | আসন্ন period | সদ্য শেষ period |
| due_date | period_start + `due_day_offset` | period_end + `due_day_offset` |
| সেবা | পরিশোধিত মেয়াদ (`paid_until`) পর্যন্ত | বিল না দিলে overdue নিয়মে |
`paid_until` = সর্বশেষ সম্পূর্ণ পরিশোধিত subscription period-এর শেষ তারিখ (তথ্যমূলক; suspend সিদ্ধান্ত নেয় overdue নিয়ম, ৯ নম্বর অংশ)।

## ৪. ইনভয়েস তৈরি
### Job: `GenerateInvoices` (প্রতিদিন, tenant-ভিত্তিক, সকাল/কম ট্রাফিকে)
```
run_key = "invoice-gen:{tenant}:{date}"  // billing_runs-এ unique
প্রার্থী = connections WHERE status = active                       // paused: `pause.billing` নীতি
           AND billing_type in (prepaid_invoice, postpaid)
           AND next_bill_date <= today + generate_days_before
           AND billing.suspended.continue_billing অনুমতি দেয়            // ডিফল্ট: disabled স্তরে নতুন বিল নয়
প্রতি প্রার্থীর জন্য (chunk ৫০০, প্রতি কাস্টমার আলাদা transaction):
  1. ঐ period-এর scheduled package change থাকলে **শুধু দামের জন্য পড়া** (প্রয়োগ নয়; `priced_invoice_id` সেট)।
     package_id ও রাউটার profile বদলায় effective_on-এ (§১০)
  2. period নির্ণয় (CycleCalculator)
  3. item_key = "sub:conn:{id}:{period_start}" সক্রিয় (`active_item_key`) আছে? থাকলে skip (idempotent)
  4. দাম, ছাড়, proration, VAT গণনা
  5. ইনভয়েস + আইটেম লেখা, journal (৮ নম্বর; period ভবিষ্যতে হলে UNEARNED_REVENUE)
  6. wallet auto-apply (যদি চালু) — একই transaction-এ, event consumer-এ নয়
  7. রিসেলার wholesale কাটা (`deduct_on = invoice` হলে) — একই transaction-এ (§১১)
  8. connections.next_bill_date এগিয়ে দেওয়া
  9. ইভেন্ট: InvoiceIssued (শুধু পরিণতি: SMS, রিপোর্ট)
```
- এক কাস্টমারের ব্যর্থতা বাকিদের আটকায় না; ব্যর্থ তালিকা `billing_runs.stats`-এ ও অ্যালার্ট।
- জব দুইবার চললে/মাঝপথে ক্র্যাশ করলে নিরাপদ (`active_item_key` unique)।
- সব tenant একই মিনিটে শুরু করে না: tenant-ভেদে নির্ধারিত jitter (০–৬০ মিনিট) ও tenant-প্রতি worker সীমা (03 ডক, queue fairness)।

### বিলিং মোড
- `per_connection`: প্রতি সংযোগের আলাদা ইনভয়েস।
- `consolidated`: কাস্টমারের সব সংযোগের আইটেম একটি ইনভয়েসে, **এক সাধারণ period-এ (co-term)**। নতুন সংযোগ যোগ হলে প্রথমবার কাস্টমারের anchor পর্যন্ত আংশিক prorate, তারপর সবার একই period। (ভিন্ন anchor রাখলে prepaid-এ একটি সংযোগ এক মাস পিছিয়ে বিল হতো।) `per_connection` থেকে `consolidated`-এ বদলে প্রথম ইনভয়েসে anchor-সমন্বয়ের prorate।
- মোড বদলালে পরের সাইকেল থেকে; চলমান ইনভয়েস অপরিবর্তিত।

### Proration (নতুন সংযোগ/মাঝ-সাইকেল)
`billing.proration.method`:
| মেথড | নিয়ম |
|---|---|
| `daily` | `দাম × বাকি দিন ÷ period-এর দিন` (যোগদানের দিন সহ) |
| `half_month` | ১–১৫ তারিখে যোগ দিলে পূর্ণ, ১৬ বা পরে অর্ধেক |
| `full_month` | পূর্ণ মাসের দাম |
| `free_until_next_cycle` | বাকি অংশ ফ্রি, পরের সাইকেল থেকে বিল |
`days_basis`: `actual_days` (মাসের প্রকৃত দিন) বা `30`।

**উদাহরণ ১:** কাস্টমার ২০ ডিসেম্বর যোগ দিল, প্যাকেজ ৳৫০০, calendar_month, `daily`, `nearest_1`।
- বাকি দিন = ২০..৩১ = ১২; মাস ৩১ দিন
- ৫০০০০ পয়সা × ১২ ÷ ৩১ = ১৯৩৫৪.৮৪ → পূর্ণ টাকায় রাউন্ড = **৳১৯৪**
- সংযোগ ফি ৳১০০০ (VAT ছাড়া ধরলে) → প্রথম ইনভয়েস মোট **৳১১৯৪**
- ১ জানুয়ারি থেকে পূর্ণ ৳৫০০।

## ৫. দাম, ছাড় ও VAT
### দাম
`package_prices` থেকে period শুরুর তারিখে কার্যকর দাম। রিসেলারের কাস্টমারে বিক্রয়মূল্য (retail) ও wholesale দুটোই ইনভয়েসের `meta`-এ স্ন্যাপশট।

### ছাড় (`discounts`)
- প্রয়োগ: item-স্তরে নেগেটিভ লাইন (`kind=discount`), সীমা `billing.discount.max_percent_without_approval`।
- একাধিক ছাড় একসাথে `billing.discount.stackable` অনুযায়ী; stack হলে ক্রম: নির্দিষ্ট (customer) → প্যাকেজ → প্রচার।

### VAT
- `exclusive`: VAT = করযোগ্য × হার।
- `inclusive`: মোট = দাম; VAT = `মোট × হার ÷ (১০০০০ + হার)` (basis point), নেট = মোট − VAT।
- করযোগ্য ভিত্তি = সাবটোটাল − ছাড় (প্যাকেজ ও যেসব আইটেমে `vat_applicable`)।

**উদাহরণ ২ (exclusive, ছাড়সহ):** প্যাকেজ ৫০০, ছাড় ৫০ → করযোগ্য ৪৫০; VAT ৫% = ২২.৫০ → পূর্ণ টাকায় ২৩; **মোট ৪৭৩**।
Journal (period চলমান বা অতীত, যেমন postpaid): Dr AR_CUSTOMER ৪৭৩, Dr DISCOUNT_GIVEN ৫০ / Cr REVENUE_SUBSCRIPTION ৫০০, Cr VAT_PAYABLE ২৩ (ডেবিট ৫২৩ = ক্রেডিট ৫২৩ ✓)।
Journal (অগ্রিম prepaid, period ভবিষ্যতে; §৮.১): issue-এ Dr AR_CUSTOMER ৪৭৩ / Cr UNEARNED_REVENUE ৪৫০, Cr VAT_PAYABLE ২৩; period শুরুর দিনে Dr UNEARNED_REVENUE ৪৫০, Dr DISCOUNT_GIVEN ৫০ / Cr REVENUE_SUBSCRIPTION ৫০০ ✓।

**উদাহরণ ৩ (inclusive):** দাম ৫০০ VAT-সহ, হার ৫%।
- VAT = ৫০০০০ × ৫০০ ÷ ১০৫০০ = ২৩৮০.৯৫ → ২৩৮১ পয়সা (৳২৩.৮১); নেট = ৪৭৬১৯ (৳৪৭৬.১৯); যোগফল ৫০০.০০ ✓।

### Late fee
`billing.late_fee.*` চালু থাকলে due + `after_days` দিনে একটি **আলাদা ইনভয়েস** (`type=late_fee`, আইটেম `kind=late_fee`, `item_key = latefee:{invoice_id}`, একবারই)। মূল issued ইনভয়েসে আইটেম যোগ হয় না (issued ইনভয়েস অপরিবর্তনীয়, §৬)। Late fee নিজে আবার late fee আনে না। VAT প্রযোজ্য কি না আলাদা সেটিং (প্রস্তাব: না)। মূল ইনভয়েস void হলে late fee ইনভয়েসও void।

## ৬. ইনভয়েস অবস্থা
```mermaid
stateDiagram-v2
  [*] --> draft
  draft --> issued : issue
  issued --> partial : আংশিক allocation
  partial --> paid : বাকি পরিশোধ
  issued --> paid : পূর্ণ পরিশোধ
  issued --> void : বাতিল (কোনো allocation নেই)
  partial --> void : আগে allocation reversal
  issued --> written_off
  partial --> written_off
  paid --> [*]
```
- `overdue` কোনো সংরক্ষিত অবস্থা নয়; গণনা করা (`due_date + grace < আজ` এবং বকেয়া > ০)।
- Issued ইনভয়েসের পরিমাণ বদলানো যায় না, নতুন আইটেমও যোগ হয় না। ভুল হলে **credit note / adjustment** বা void + নতুন ইনভয়েস। Void-এ একই transaction-এ আইটেমের `voided_at` সেট হয়, তাই `active_item_key` মুক্ত হয়ে সংশোধিত নতুন ইনভয়েস একই period-এ বানানো যায় (08 ডক)।
- `paid` ইনভয়েস void করতে হলে আগে payment/allocation reversal।

## ৭. পেমেন্ট ও Allocation
### প্রবাহ (এক DB transaction)
```
PaymentService::receive(customer, amount, method, channel, money_account, idempotency_key, trx_id?, target_connection?)
  1. idempotency_key/`method+trx_id` আগে আছে? থাকলে আগের ফলই ফেরত
  2. কাস্টমারের party_balances সারি লক (SELECT … FOR UPDATE); রিসেলার জড়িত হলে তারপর রিসেলার সারি
  3. payment রেকর্ড (completed)
  4. AllocationService (নিচে; multi-connection নীতি সহ)
  5. recharge সংযোগ হলে ও `recharge.auto_apply = on_payment`: রিচার্জ (§২০.৩)
  6. রিসেলার margin/wholesale/কমিশন পোস্টিং (§১১)
  7. LedgerService journals (৩–৬ সবকিছুর)
  8. invoices.paid_minor/status, party_balances আপডেট
  9. ConnectionStateService::reevaluate → holds, network_commands ও SMS outbox সারি (dispatch commit-এর পরে)
commit -> ইভেন্ট PaymentCompleted (শুধু পরিণতি: রসিদ SMS, ড্যাশবোর্ড, রিপোর্ট)
```
**নিয়ম:** সব আর্থিক পোস্টিং (auto-apply, auto-recharge, wholesale, margin, কমিশন) এই transaction-এর **ভেতরে**। event consumer কখনো journal লেখে না; consumer ব্যর্থ হলে টাকা wallet-এ পড়ে থেকে লাইন কাটা থাকার ঝুঁকি তাই থাকে না।
### Allocation
`payment.allocation.order`: `oldest_first` (due_date ক্রমে), `newest_first`, `specified` (ব্যবহারকারী ইনভয়েস বাছে)।
1. outstanding ইনভয়েসগুলো ক্রমে সাজাও।
2. প্রতিটিতে `min(বাকি পেমেন্ট, ইনভয়েস বকেয়া)` allocate।
3. অবশিষ্ট থাকলে `payment.overpay.handling`: `wallet` (ডিফল্ট) → `CUSTOMER_WALLET`; `reject` → প্রবেশের আগেই আটকানো; `refund_pending` → প্রত্যাখ্যাত তালিকায়।

**Partial policy:** `allow`, `min_percent` (কোনো ইনভয়েসের বিপরীতে ন্যূনতম % না হলে পেমেন্ট প্রত্যাখ্যান বা wallet-এ), `reject` (শুধু পূর্ণ বকেয়া)। প্রত্যাখ্যান শুধু সিঙ্ক চ্যানেলে (কাউন্টার, collector, রিসেলার ক্যাশ); gateway/SMS-forward/statement-এ টাকা এসে গেছে, তাই wallet বা `refund_pending` (09 ডক §২.৩)।

**একাধিক সংযোগ (multi-connection নীতি):** wallet ও পেমেন্ট কাস্টমার-স্তরে, কিন্তু কাস্টমার সাধারণত নির্দিষ্ট সংযোগ চালু রাখতে টাকা দেয়।
1. পেমেন্টে `target_connection` থাকলে (reference/PPPoE ইউজার, intent, collector-এর বাছাই) আগে সেই সংযোগের বকেয়া/রিচার্জ।
2. না থাকলে `payment.multi_connection.order` (ডিফল্ট): **সীমিত/বন্ধ সংযোগ আগে** → নিকটতম মেয়াদ (recharge) → পুরোনো ইনভয়েস।
3. মিশ্র বিলিং টাইপে (এক সংযোগ recharge, এক ইনভয়েস) wallet auto-apply ও auto-recharge একই ক্রম মেনে চলে, যাতে দুটো একই টাকার জন্য প্রতিযোগিতা না করে।
এই নিয়ম একটি `PaymentTargetPolicy` ক্লাসে, টেস্টসহ।

**উদাহরণ ৪:** INV-নভেম্বর ৳৫০০ (overdue), INV-ডিসেম্বর ৳৫০০। পেমেন্ট ৳৭০০, `oldest_first`।
- নভেম্বর: ৫০০ → paid
- ডিসেম্বর: ২০০ → partial (বাকি ৩০০)
Journal: Dr CASH ৭০০ / Cr AR_CUSTOMER ৭০০; allocation দুটি সারি।

**উদাহরণ ৫ (overpay):** বকেয়া ৫০০, পেমেন্ট ১২০০, `wallet` → ৫০০ ইনভয়েসে, ৭০০ wallet-এ।
Journal: Dr CASH ১২০০ / Cr AR_CUSTOMER ৫০০, Cr CUSTOMER_WALLET ৭০০।

### উৎসে কর কর্তন (AIT/VDS, কর্পোরেট কাস্টমার)
কর্পোরেট কাস্টমার প্রায়ই বিল থেকে উৎসে আয়কর (AIT) ও ক্ষেত্রবিশেষে VAT (VDS) কেটে বাকিটা দেয়, সাথে সার্টিফিকেট। এটি রেকর্ড না হলে ইনভয়েস `partial` থাকে, কাস্টমার overdue হয়ে লাইন কাটা পড়ে।
- `PaymentService::receive` ঐচ্ছিক `deductions[]` (kind, amount, certificate_no?) নেয় (`tax.withholding.enabled`, অনুমতি `payments.tax_deduction.record`)। নিষ্পত্তির মোট = নগদ + কর্তন; allocation এই মোট দিয়ে, একই transaction-এ।
- Journal: Dr CASH/BANK (নগদ) + Dr `AIT_RECEIVABLE` / `VDS_RECEIVABLE` (কর্তন) / Cr AR_CUSTOMER (মোট)।
- কর্তন `awaiting_certificate` থাকলে `tax.withholding.certificate_due_days` পরে অ্যালার্ট; `rejected` হলে শুধু কর্তনের reversal (AR আবার খোলে; reversal-এ স্বয়ংক্রিয় suspend নয়, নিচের নিয়ম)।
- VDS সার্টিফিকেট (Mushak-6.6) পেয়ে VAT রিটার্নে সমন্বয়: Dr VAT_PAYABLE / Cr VDS_RECEIVABLE। হার ও পোস্টিং হিসাবরক্ষকের sign-off সাপেক্ষ (15 ডক §ক.৫)।

**উদাহরণ ৫ক:** ইনভয়েস ৳১০,০০০, কাস্টমার ৫% AIT কেটে ৳৯,৫০০ ব্যাংকে দিল। Journal: Dr BANK ৯,৫০০, Dr AIT_RECEIVABLE ৫০০ / Cr AR_CUSTOMER ১০,০০০ ✓; ইনভয়েস `paid`, কর্তন `awaiting_certificate`।

### Wallet প্রয়োগ
- নতুন ইনভয়েসে (`billing.auto_apply_wallet`): Dr CUSTOMER_WALLET / Cr AR_CUSTOMER (পরিমাণ = min(wallet, ইনভয়েস))।
- ম্যানুয়ালি বা portal থেকে "wallet দিয়ে পরিশোধ" একই পথে।
- Wallet থেকে refund: Dr CUSTOMER_WALLET / Cr CASH (অনুমোদন সীমা সহ)।

### Reversal ও Refund
- **ভুল পেমেন্ট:** `reversal` journal (সব লাইন উল্টো), allocation reversal, ইনভয়েস আবার outstanding, payment=`reversed`। `payment.manual.edit_window_hours`-এর পরে অনুমোদন লাগে।
- **Reversal-এ স্বয়ংক্রিয় suspend নয়:** ইভেন্ট `PaymentReversed`, পরবর্তী নির্ধারিত DuePolicy রানে সিদ্ধান্ত (যাতে ভুলের সাথে সাথে লাইন না কাটে)।
- **Refund:** payment-এর বিপরীতে (`refunds`), পরিমাণ ≤ গৃহীত − আগের refund।
- **Credit note:** ইনভয়েসের বকেয়া কমায় (Dr REVENUE/DISCOUNT… / Cr AR_CUSTOMER)।
- **Write-off:** Dr WRITE_OFF_EXPENSE / Cr AR_CUSTOMER, অনুমোদন সাপেক্ষে।
- **Write-off-এর পরে আদায়:** written_off ইনভয়েস আর outstanding নয়; টাকা এলে প্রথমে "পুনরুদ্ধার" হিসেবে: Dr CASH/BKASH… / Cr BAD_DEBT_RECOVERED (ইনভয়েসের `meta`-তে recovered যোগফল), বাকি থাকলে সাধারণ নিয়মে।

## ৮. Ledger পোস্টিং ম্যাট্রিক্স (কাস্টমার)
| ঘটনা | Debit | Credit |
|---|---|---|
| ইনভয়েস ইস্যু (period চলমান/অতীত) | AR_CUSTOMER (মোট), DISCOUNT_GIVEN | REVENUE_SUBSCRIPTION / REVENUE_CONNECTION_FEE, VAT_PAYABLE |
| ইনভয়েস ইস্যু (অগ্রিম, period ভবিষ্যতে) | AR_CUSTOMER (মোট) | UNEARNED_REVENUE (নেট), VAT_PAYABLE |
| আয় স্বীকৃতি (period শুরুর দিনে) | UNEARNED_REVENUE, DISCOUNT_GIVEN | REVENUE_SUBSCRIPTION |
| ক্যাশ/মোবাইল পেমেন্ট | CASH_ON_HAND / BKASH_CLEARING / NAGAD_CLEARING / BANK (লাইনে `money_account` পার্টি) | AR_CUSTOMER (+ CUSTOMER_WALLET অতিরিক্ত) |
| রিচার্জ (wallet থেকে) | CUSTOMER_WALLET | REVENUE_SUBSCRIPTION (চলতি মাস) + UNEARNED_REVENUE (ভবিষ্যৎ মাস), VAT_PAYABLE |
| write-off-এর পরে আদায় | CASH/BKASH… | BAD_DEBT_RECOVERED |
| উৎসে কর কর্তনসহ পেমেন্ট | CASH/BANK (নগদ), AIT_RECEIVABLE / VDS_RECEIVABLE (কর্তন) | AR_CUSTOMER (মোট) |
| VDS সার্টিফিকেট সমন্বয় | VAT_PAYABLE | VDS_RECEIVABLE |
| এজেন্ট-রিসেলারের কাস্টমারের ইনভয়েস (`gross`) | AR_CUSTOMER (retail), RESELLER_COMMISSION_EXPENSE (margin) | REVENUE_SUBSCRIPTION (retail), VAT_PAYABLE, RESELLER_MARGIN_PAYABLE (margin) |
| wallet প্রয়োগ | CUSTOMER_WALLET | AR_CUSTOMER |
| gateway ফি (ISP বহন) | GATEWAY_FEE_EXPENSE | BKASH_CLEARING |
| credit note | REVENUE (+ VAT_PAYABLE) | AR_CUSTOMER |
| write-off | WRITE_OFF_EXPENSE | AR_CUSTOMER |
| refund | CUSTOMER_WALLET বা AR_CUSTOMER | CASH/BKASH… |
| reversal | মূল journal-এর উল্টো | মূল journal-এর উল্টো |
| late fee | AR_CUSTOMER | LATE_FEE_REVENUE |
| opening balance | AR_CUSTOMER (বকেয়া) বা OPENING_BALANCE_EQUITY | OPENING_BALANCE_EQUITY বা CUSTOMER_WALLET (advance) |

প্রতিটি journal-এর `idempotency_key` (`invoice:{id}`, `payment:{id}`, `alloc:{payment}:{invoice}`, `recognize:{invoice|recharge}:{id}:{month}`...) ও `business_date`।

### ৮.১ আয় স্বীকৃতি (Revenue recognition)
সমস্যা: prepaid ইনভয়েস period শুরুর ৫ দিন আগে issue হয়; issue-তে REVENUE ক্রেডিট করলে জানুয়ারির আয় ডিসেম্বরের P&L-এ যায়, আর ৩ মাসের অগ্রিম রিচার্জে ৩ মাসের আয় এক দিনে। মাসিক আয়-ব্যয় ও Business Target রিপোর্ট ভুল দেখায়।
নিয়ম (`accounting.revenue_recognition = service_period`, ডিফল্ট):
- period-এর শুরু issue/রিচার্জের দিন বা আগে হলে সরাসরি REVENUE।
- period ভবিষ্যতে হলে `UNEARNED_REVENUE`; দৈনিক `RecognizeRevenue` জব period শুরুর দিনে স্থানান্তর করে (বহু-মাস রিচার্জে প্রতি মাসে এক ভাগ)।
- void/credit note/রিচার্জ reversal-এ অস্বীকৃত অংশ UNEARNED থেকে, স্বীকৃত অংশ REVENUE থেকে উল্টায়।
- VAT-এর tax point: `tax.vat.tax_point` (ডিফল্ট `invoice`: ইনভয়েসে ইস্যুর দিন, recharge-এ পেমেন্ট প্রয়োগের দিন, wallet-এ অগ্রিম জমায় নয়)। হিসাবরক্ষক যদি বলেন অগ্রিম জমাতেই VAT দায় হয় (`earliest_of_invoice_or_payment`), তাহলে wallet জমায় VAT ভাগ পোস্ট হবে আর পরের ইনভয়েসে সেই অংশে আবার VAT হবে না; এটা কাঠামোগত, তাই P4-এর আগে সিদ্ধান্ত (15 ডক §ক.৩ প্রশ্ন ২)।
- VAT শুধু `tax.registration_type = vat_registered` tenant-এ (09 ডক §২.২)।

## ৯. Due, Overdue ও Suspension সিদ্ধান্ত (DuePolicy)
Billing শুধু সিদ্ধান্ত নেয়; command তৈরি করে `network_commands` outbox-এ (নেটওয়ার্ক স্তর চালায়)।

> suspend/reactivate সরাসরি কমান্ড নয়। বিলিং শুধু `billing_overdue`/`validity_expired` **hold** যোগ/সরায়; `ServiceStateResolver` স্তর (full/restricted/disabled) ও ladder নির্ধারণ করে, কমান্ড বানায় `ConnectionStateService`। বিস্তারিত: [12-suspension-state-machine.md](12-suspension-state-machine.md)।

### দৈনিক জব `EvaluateDue` (কনফিগারযোগ্য সময়, ডিফল্ট ১০:০০)
প্রতি `status = active` ইনভয়েস-ভিত্তিক সংযোগে:
```
overdue_amount = Σ outstanding(invoice) WHERE due_date + grace_days < আজ   // late_fee ইনভয়েসসহ
grace_days     = suspend.grace_days (connection > customer > package > reseller > pop > zone > branch > tenant)
SKIP যদি: suspend.enabled = false, সক্রিয় suspension_exemption, overdue_amount < suspend.min_due_minor
SKIP যদি: আজ weekdays_off/ছুটি তালিকায়
যদি overdue_amount > 0:
   billing_overdue hold যোগ (আগে থাকলে no-op; promise/আংশিক পেমেন্টে deferred_until)
   ConnectionStateService::reevaluate(conn, NightlySweep)
      -> resolver স্তর ও ladder ধাপ -> নিরাপত্তা বেষ্টনী (12 ডক §৬) -> state_version++
      -> network_commands (key = "svc:{conn}:{state_version}:{step}") + SMS outbox
যদি overdue_amount = 0 ও hold আছে: hold মুক্ত, reevaluate
```
সতর্ক SMS (`warn_before_hours`) আগের দিনের রানে যায়; ব্যর্থ হলে `suspend.require_warning_sent` গার্ড।
### Reactivation (ঘটনা-চালিত, `PaymentCompleted`)
`reactivate.required_paid`:
- `full`: overdue_amount == ০ (নতুন/অনাগত ইনভয়েস নয়, শুধু overdue গুলো)
- `min_percent`: overdue-এর ন্যূনতম % পরিশোধ → hold মুছে না, `deferred_until = আজ + reactivate.partial_defer_days` (নইলে পরের রাতেই আবার সীমিত হয়ে ফ্ল্যাপিং)
- `any`: যেকোনো পেমেন্ট → একইভাবে deferral
শর্ত মিললে এবং `reactivate.auto`: hold মুক্ত/স্থগিত → reevaluate → target `full` কমান্ড (network-high) + SMS। `reactivate.fee_minor` থাকলে ফি **চালুর শর্তের অংশ**, আর কাস্টমারকে পেমেন্টের আগেই "চালু করতে মোট ৳X" দেখানো হয় (পোর্টাল, walled garden, SMS), যাতে বকেয়া শোধের পরে নতুন ফি দেখে কাস্টমার বিভ্রান্ত না হয়।

**উদাহরণ ৪-এর ধারাবাহিকতা:** পেমেন্ট ৭০০-এর পর নভেম্বর পরিশোধিত, ডিসেম্বরের ৩০০ বাকি কিন্তু overdue নয় → overdue_amount = ০ → `full` শর্ত মিলল → পুনরায় চালু।

### Promise-to-pay
`promises` সক্রিয় থাকলে বিলিং hold-এর `deferred_until = promised_until` (hold থাকে, কার্যকর স্তর full)। মেয়াদ শেষে পরের রানে স্বাভাবিক নিয়ম। ইনভয়েস বা `expires_on` কখনো বদলায় না। সীমা `promise.max_days`, `max_per_month`।

### Prepaid ও expiry
Prepaid-এ ইনভয়েস আগে আসে, তাই একই overdue নিয়মই কাজ করে। অতিরিক্ত: `paid_until` দেখানো ও "আগামী ৩ দিনে মেয়াদ শেষ" তালিকা।

## ১০. প্যাকেজ বদল
### Immediate
`package_change.proration`:
- `charge_difference`: `(নতুন − পুরোনো) × বাকি দিন ÷ period দিন` (শুধু বাড়লে চার্জ; কমলে ক্রেডিট নয় যদি নীতি `none`)।
- `credit_unused`: পুরোনোর অব্যবহৃত অংশ ক্রেডিট + নতুনের বাকি অংশ চার্জ।
- `none`: পরের সাইকেল থেকে নতুন দাম।

**উদাহরণ ৬:** ১৬ ডিসেম্বর ৫০০ → ৮০০, বাকি দিন ১৬ (১৬..৩১), মাস ৩১ দিন।
- `charge_difference`: ৩০০ × ১৬ ÷ ৩১ = ১৫৪.৮৪ → **৳১৫৫** (adjustment আইটেম)
- `credit_unused`: ক্রেডিট ৫০০ × ১৬ ÷ ৩১ = ২৫৮.০৬ → ২৫৮; চার্জ ৮০০ × ১৬ ÷ ৩১ = ৪১২.৯০ → ৪১৩; নেট = ৪১৩ − ২৫৮ = **৳১৫৫** ✓ (দুই পদ্ধতি একই ফল)।
তারপর নেটওয়ার্ক: `set_profile` + (সেটিং অনুযায়ী) `disconnect_session`।

### Next cycle
`scheduled_package_changes` সারি (`effective_on` = পরের period শুরু)। দুটি আলাদা কাজ, আলাদা সময়ে:
1. **দাম:** `GenerateInvoices` (period-এর ৫ দিন আগে) ওই period-এর ইনভয়েসে **নতুন প্যাকেজের দাম** ধরে ও `priced_invoice_id` সেট করে (নইলে পুরোনো দামে বিল হতো)।
2. **প্রয়োগ:** `ApplyScheduledPackageChanges` জব `effective_on`-এর দিন `package_id` বদলায় ও রাউটারে `set_profile` পাঠায়। ইনভয়েসের দিনে নয়; নইলে downgrade-এ কাস্টমার পরিশোধিত গতি ৫ দিন আগে হারাত।
- ইনভয়েস হয়ে যাওয়ার পরে কাস্টমার scheduled change বাতিল করলে: দামের পার্থক্য credit note (বা debit note), audit সহ।

### নিয়ন্ত্রণ
`package_change.min_interval_days`, `modes_allowed`, upgrade/downgrade ডিফল্ট ভিন্ন, ফি। বকেয়া থাকলে বদলানো যাবে কি না (প্রস্তাবিত: overdue থাকলে immediate upgrade নয়)।

## ১১. রিসেলার বিলিং
**পরিভাষা:** `RESELLER_WALLET` = ISP-র কাছে রিসেলারের জমা (liability)। ক্রেডিট ব্যালান্স = রিসেলারের পাওনা/অগ্রিম। ডেবিট দিকে গেলে (ঋণাত্মক) রিসেলার ISP-কে দেবে, `credit_limit_minor` পর্যন্ত।

**উদাহরণ ৭:** কাস্টমারের retail ৳৫০০, ISP-কে wholesale ৳৩৮০, margin ৳১২০।

**ইনভয়েস (`accounting.reseller_revenue_presentation = gross`, ডিফল্ট; এজেন্ট-রিসেলারে ISP principal):** Dr AR_CUSTOMER ৫০০, Dr RESELLER_COMMISSION_EXPENSE ১২০ / Cr REVENUE_SUBSCRIPTION ৫০০, Cr RESELLER_MARGIN_PAYABLE ১২০ ✓। VAT থাকলে তার ভিত্তি retail ৫০০, চালান ISP-র BIN-এ।
**বিকল্প `net`:** Dr AR_CUSTOMER ৫০০ / Cr REVENUE_SUBSCRIPTION ৩৮০, Cr RESELLER_MARGIN_PAYABLE ১২০ ✓ (ISP-র রাজস্ব শুধু wholesale)।
দুই ক্ষেত্রেই AR ৫০০ ও MARGIN_PAYABLE ১২০ একই, তাই নিচের চ্যানেল A/B ও clearing পোস্টিং অপরিবর্তিত। কোনটি, তা হিসাবরক্ষকের sign-off (15 ডক §ক.৪ প্রশ্ন ১)।

### মোড `reseller_wallet` (ডিফল্ট), `wholesale_deduct_on = payment`
- **চ্যানেল A: রিসেলার নগদ নিল** (কাস্টমারের টাকা রিসেলারের হাতে): 
  Dr RESELLER_WALLET ৩৮০, Dr RESELLER_MARGIN_PAYABLE ১২০ / Cr AR_CUSTOMER ৫০০।
  ফল: রিসেলারের wallet ৩৮০ কমল (ISP-র wholesale পরিশোধ), margin রিসেলার নিজের কাছে রাখল।
- **চ্যানেল B: কাস্টমার ISP-র gateway-তে দিল** (bKash portal): 
  Dr BKASH_CLEARING ৫০০ / Cr AR_CUSTOMER ৫০০; আর Dr RESELLER_MARGIN_PAYABLE ১২০ / Cr RESELLER_WALLET ১২০।
  ফল: ISP-র হাতে নগদ ৫০০, রিসেলারের wallet-এ margin ১২০ জমা।

### `wholesale_deduct_on = invoice` বা `activation`
> **সংশোধন:** আগের খসড়ায় কাটা সরাসরি `AR_CUSTOMER` ক্রেডিট করত। তাতে কাস্টমারের AR ১২০ দেখাত অথচ ইনভয়েস বকেয়া ৫০০, ফলে `Σ AR = Σ বকেয়া ইনভয়েস` ইনভ্যারিয়েন্ট ও কাস্টমার স্টেটমেন্ট দুটোই ভাঙত। এখন কাটা যায় আলাদা clearing অ্যাকাউন্টে; AR শুধু কাস্টমার-পেমেন্টের allocation-এ কমে।
- ঘটনার সময় wholesale অংশ wallet থেকে আগাম কাটা: Dr RESELLER_WALLET ৩৮০ / Cr RESELLER_WHOLESALE_CLEARING ৩৮০।
- তারপর রিসেলার নগদ নিলে (A, পেমেন্ট রেকর্ড + allocation ৫০০): Dr RESELLER_WHOLESALE_CLEARING ৩৮০, Dr RESELLER_MARGIN_PAYABLE ১২০ / Cr AR_CUSTOMER ৫০০ ✓ (AR ০, clearing ০; রিসেলারের wallet −৩৮০ = wholesale পরিশোধ, হাতে ৫০০ নগদ, নেট margin ১২০)।
- কাস্টমার ISP-কে দিলে (B): Dr BKASH ৫০০ / Cr AR_CUSTOMER ৫০০; আর Dr RESELLER_WHOLESALE_CLEARING ৩৮০ / Cr RESELLER_WALLET ৩৮০ (আগাম কাটা ফেরত); Dr RESELLER_MARGIN_PAYABLE ১২০ / Cr RESELLER_WALLET ১২০ (margin) → ডেবিট ১০০০ = ক্রেডিট ১০০০ ✓ (wallet নেট +১২০)।
- ইনভয়েস void/credit note হলে অনাদায়ী অংশের clearing ফেরত: Dr RESELLER_WHOLESALE_CLEARING / Cr RESELLER_WALLET।
- ইনভয়েস/activation-এর সময় wallet যথেষ্ট না হলে (`balance − wholesale < −credit_limit`): ইনভয়েস `issued` হয় কিন্তু সংযোগ নবায়ন/activation আটকে "রিসেলার তহবিল অপেক্ষমাণ" তালিকায়; `reseller.low_balance` নীতি অনুযায়ী `warn` / `block_new` / `suspend_customers`।

### মোড `wholesale_prepaid`
রিসেলার আগে top-up (`reseller_topups` → Dr BKASH/CASH / Cr RESELLER_WALLET)। নবায়নে wholesale কাটা; কাস্টমারের টাকা রিসেলার নিজের কাছে রাখে (পেমেন্ট চ্যানেল A-র মতোই)।

### মোড `isp_direct`
কাস্টমারের পুরো বিল ISP পায় (AR retail = ৫০০, রাজস্ব ৫০০), রিসেলার শুধু কমিশন পায়: পেমেন্টে Dr COMMISSION_EXPENSE / Cr RESELLER_WALLET (`reseller.commission.on` = payment/invoice)।

### Sub-reseller
উপরের চেইন ধরে প্রতি স্তরের margin আলাদা `RESELLER_MARGIN_PAYABLE` পার্টি-লাইনে; wholesale চেইন (ISP→R1→R2)। বাস্তবায়নে `reseller_package_rates`-এর স্তর-ভিত্তিক দাম আর `path` ব্যবহার। চেইনের একাধিক রিসেলার লক করতে হলে সবসময় root → leaf ক্রমে (`path` অনুযায়ী)।

### VAT ও হিসাব-মডেল (হিসাবরক্ষকের সিদ্ধান্ত, roadmap ব্লকার #২৬)
প্রস্তাব (বিস্তারিত ও প্রশ্ন: 15 ডক §ক.৪):
- **এজেন্ট-রিসেলার (`resellers.kind = agent`):** ISP-ই শেষ কাস্টমারের বিক্রেতা (principal), রিসেলার এজেন্ট। চালান (Mushak) ISP-র BIN-এ, VAT-এর ভিত্তি retail দাম; তাই retail দাম সিস্টেমে থাকতেই হবে (`reseller_package_rates`)। `wholesale_prepaid` ও রিসেলার-রিচার্জেও একই।
- **লাইসেন্সধারী sub-ISP (`resellers.kind = licensed`):** tenant-এর ভেতরে "রিসেলার sub-ledger" নয়। Sub-ISP নিজের tenant নেয় (নিজের কাস্টমার, VAT, ledger); upstream ISP-র tenant-এ সে একটি B2B কাস্টমার (wholesale প্যাকেজ, মাসিক ইনভয়েস)। চলমান রিসেলারকে এভাবে সরাতে migration পাইপলাইন দিয়ে tenant split (07 ডক)।
- রিসেলার নিজে retail দাম ঠিক করলে (সিস্টেমে না জানিয়ে) সে কার্যত principal; হিসাবরক্ষক নিশ্চিত করলে তাকে দ্বিতীয় পথে নেওয়া হবে।

## ১২. কনকারেন্সি, Idempotency, Outbox
- **লক ক্রম (ডেডলক এড়াতে):** সবসময় `customer` → `reseller` (চেইনে root → leaf) ক্রমে row লক। সিস্টেম অ্যাকাউন্টের (REVENUE, CASH…) cache সারি নেই, তাই সব পেমেন্ট একটি hot-row-এ আটকায় না। বড় রিসেলারের wallet সারি hot হতে পারে; নাইটলি জবে একই রিসেলারের কাস্টমার একই worker-এ ক্রমানুসারে।
- Payment: `idempotency_key` ও `(method, trx_id)` unique; একই অনুরোধ দ্বিতীয়বার এলে আগের ফলই ফেরত।
- Job: `billing_runs.run_key`, ইনভয়েস `active_item_key` (`sub:conn:{id}:{period_start}`), late fee `latefee:{invoice_id}`, রিচার্জ `active_recharge_key`, সার্ভিস কমান্ড `svc:{conn}:{state_version}:{step}`।
- **Outbox:** commit-এর **ভেতরে** `network_commands`/`sms_messages` সারি লেখা, commit-এর **পরে** queue-তে dispatch। Redis ডাউন থাকলে সারি `pending`, scheduler তুলে নেয়।
- **রাতের কনসিস্টেন্সি জব:** (ক) journal ব্যালান্সড, (খ) `invoices.paid_minor` = allocation যোগফল, (গ) `party_balances` (account+party) = journal_lines যোগফল, (ঘ) wallet ঋণাত্মক নয় (credit_limit বাদে), (ঙ) প্রতি ইনভয়েসে সাবটোটাল−ছাড়+VAT = মোট, (চ) প্রতি কাস্টমারে AR = বকেয়া ইনভয়েস যোগফল, (ছ) `UNEARNED_REVENUE` = অস্বীকৃত period-এর যোগফল, (জ) প্রতি রিসেলারে `RESELLER_WHOLESALE_CLEARING` = আগাম কাটা কিন্তু অনিষ্পন্ন ইনভয়েসের wholesale যোগফল, (ঝ) audit/journal hash-chain অক্ষত, (ঞ) `AIT_RECEIVABLE`/`VDS_RECEIVABLE` = অনিষ্পন্ন (`awaiting_certificate`/`received` কিন্তু অসমন্বিত) কর্তনের যোগফল। ব্যর্থ হলে অ্যালার্ট।

## ১৩. Policy Snapshot
ইনভয়েস তৈরির সময় প্রযোজ্য সব নীতি `invoices.policy_snapshot` (json) এ: billing_mode, cycle, proration method, VAT হার/mode, rounding, ছাড় আইডি, রিসেলার wholesale/retail। পরে সেটিং বদলালেও পুরোনো ইনভয়েস ব্যাখ্যা ও পুনর্গণনাযোগ্য।

## ১৪. Edge Case
- মাসের ২৯/৩০/৩১ তারিখে anniversary; লিপ বছর।
- একই দিনে যোগ ও বাতিল; ছোট period (১ দিন)।
- সংযোগ terminate মাঝ-সাইকেলে: `billing.terminate.refund_unused` (ডিফল্ট off), পোস্টপেইডে শেষ আংশিক বিল।
- সীমিত/বন্ধ অবস্থায় নতুন ইনভয়েস (`billing.suspended.continue_billing`, ডিফল্ট `while_restricted`: disabled ধাপে বিল বন্ধ, যাতে কখনো না-আসা আয়ে VAT_PAYABLE জমে না ও বকেয়া ফুলে না যায়)। terminate-এ অনাদায়ী ইনভয়েস `billing.terminate.unpaid_action` (ডিফল্ট write-off প্রস্তাব)।
- দুই ইনভয়েসের due_date একই: ক্রম `created_at`।
- একই TrxID দুই কাস্টমারে (প্রত্যাখ্যান)।
- পেমেন্ট এলো, কাস্টমার terminate: wallet-এ রেখে refund_pending।
- Backdated পেমেন্ট: `business_date` পেছনের, `posted_at` এখন; `payment.backdate.allowed_days` সীমা ও accounting period lock মানা। ব্যতিক্রম: collector-এর অফলাইন পেমেন্ট `collector.offline.max_hours`-এর মধ্যে sync হলে backdate-সীমা প্রযোজ্য নয় (টাকা হাতে, প্রত্যাখ্যান অসম্ভব); মাস lock হয়ে গেলে `business_date` = sync-এর দিন, `received_at` আসল সময়।
- একই কাস্টমারের দুই সংযোগ, পেমেন্ট এক সংযোগের জন্য: `target_connection` বা multi-connection নীতি (§৭)।
- Write-off করা ইনভয়েসের টাকা পরে এলো: `BAD_DEBT_RECOVERED` (§৭)।
- Price বদল period-এর মাঝে: ইনভয়েস শুরুর দিনের দামে; পরের period-এ নতুন।
- রিসেলারের wallet একই সময়ে দুই payment-এ ঋণাত্মক হওয়ার race (row lock)।
- Consolidated ইনভয়েসে একটি সংযোগ terminate হলে শুধু ওই আইটেমের credit note।
- Currency শুধু BDT, তাই বিনিময় হার নেই।

## ১৫. ইভেন্ট (নেটওয়ার্ক/SMS/রিপোর্ট শোনে)
`InvoiceIssued`, `InvoiceOverdue`, `PaymentCompleted`, `PaymentReversed`, `WalletCredited`, `PromiseCreated/Expired`, `ConnectionDueEvaluated`, `PackageChangeScheduled/Applied`, `ResellerFundsLow`, `RefundIssued`, `RevenueRecognized`, `BillingConverted`।
সব ইভেন্ট আর্থিক পোস্টিংয়ের **পরিণতি** জানায়; কোনো consumer journal লেখে না (§৭ নিয়ম)।

## ১৬. জব সময়সূচি (tenant টাইমজোনে)
| জব | ডিফল্ট সময় | কী |
|---|---|---|
| ApplyScheduledPackageChanges | ০০:০৫ (`effective_on`-এর দিন) | next-cycle বদল প্রয়োগ (package_id + profile) |
| ExpirePromises | ০০:১০ | promise শেষ |
| RecognizeRevenue | ০০:৩০ | period শুরু হওয়া অগ্রিম আয় UNEARNED → REVENUE |
| GenerateInvoices | ০২:০০ | ইনভয়েস (নতুন দাম scheduled change থেকে পড়ে) |
| ApplyLateFees | ০৩:৩০ | আলাদা late fee ইনভয়েস |
| LedgerConsistencyCheck | ০৪:০০ | ইনভ্যারিয়েন্ট |
| SendReminders | ১০:০০ (quiet hours বাইরে) | SMS |
| EvaluateDue / EvaluateExpiry | ১০:০০ (`suspend.time_of_day`) | overdue/মেয়াদ → holds → reevaluate |
| ResellerLowBalanceCheck | প্রতি ঘণ্টা | রিসেলার সতর্কতা |
| DailyBalanceSnapshot | ২৩:৫৯ | রিপোর্ট |
সব tenant একসাথে শুরু করে না: প্রতিটি জবে tenant-ভেদে নির্ধারিত jitter, আর tenant-প্রতি worker সীমা (03 ডক)।

## ১৭. টেস্ট ম্যাট্রিক্স
| গ্রুপ | কেস |
|---|---|
| সাইকেল | calendar/anniversary(৩১, লিপ)/custom; পরপর ১২ মাস |
| Proration | ৪ মেথড × (১ম দিন, মাঝ, শেষ দিন) × ২৮/৩০/৩১ দিনের মাস |
| রাউন্ডিং | অর্ধ-পয়সা (ধনাত্মক ও **ঋণাত্মক**), inclusive/exclusive VAT, যোগফল সমতা |
| কর ও উপস্থাপন | `not_registered` tenant-এ VAT লাইন অসম্ভব; উৎসে কর কর্তনসহ পেমেন্টে ইনভয়েস `paid` ও due-মুক্ত (উদাহরণ ৫ক); সার্টিফিকেট `rejected`-এ শুধু কর্তন উল্টায়, লাইন কাটে না; রিসেলার `gross`/`net` দুই মোডে AR, MARGIN_PAYABLE ও চ্যানেল A/B পোস্টিং অভিন্ন |
| ইনভয়েস | idempotent পুনঃচালনা, ক্র্যাশ মাঝপথে, consolidated (co-term) বনাম per_connection; **void + একই period-এ সংশোধিত ইনভয়েস**; late fee আলাদা ইনভয়েস |
| আয় স্বীকৃতি | অগ্রিম ইনভয়েস UNEARNED-এ; period শুরুতে স্থানান্তর; বহু-মাস রিচার্জ মাসে মাসে; void/reversal-এ সঠিক উল্টানো |
| পেমেন্ট | partial/min_percent/reject (শুধু সিঙ্ক চ্যানেল); overpay→wallet; একই TrxID দুইবার; concurrent দুই পেমেন্ট; `target_connection` ও multi-connection ক্রম; মিশ্র বিলিং টাইপে wallet প্রতিযোগিতা নেই |
| Allocation | oldest/newest/specified |
| Reversal | পেমেন্ট ও refund, ইনভয়েস পুনঃখোলা |
| Due | grace, promise, exempt, min_due, weekdays_off; reactivation ৩ মোড |
| প্যাকেজ বদল | উদাহরণ ৬ দুই পদ্ধতিতে সমান; next_cycle-এর ক্রম |
| রিসেলার | তিন মোড × চ্যানেল A/B × deduct_on; credit_limit সীমা; race; `deduct_on = invoice`-এ AR = বকেয়া ইনভয়েস ও clearing শূন্যে নামে |
| প্যাকেজ বদল (ক্রম) | next_cycle: ইনভয়েসে নতুন দাম, কিন্তু profile বদল `effective_on`-এ; ইনভয়েসের পরে বাতিল → credit note |
| Billing conversion | invoice → recharge ও উল্টো; খোলা ইনভয়েস/wallet/মেয়াদ রূপান্তর (§২১) |
| Ledger | প্রতি ঘটনার journal ব্যালান্সড; রাতের চেক |
| সম্পত্তি-ভিত্তিক (property-based) | যেকোনো ঘটনা-ক্রমের পরে: `Σ AR = Σ বকেয়া ইনভয়েস`, `wallet ≥ −limit`, ডেবিট = ক্রেডিট |
| Policy | প্রতিটি সেটিং-মানে ফল বদলায় (config টেস্ট) |

## ১৮. নতুন কনফিগারেশন
09 ডকে যোগ হয়েছে: `billing.postpaid.invoice_at`, `billing.vat_rounding`, `billing.terminate.refund_unused`, `billing.suspended.continue_billing` (এখন `always|while_restricted|never`), `billing.terminate.unpaid_action`, `billing.late_fee.vat`, `package_change.block_when_overdue`, `payment.multi_connection.order`, `validity.grace_counts_as_active`, `validity.charge_served_lapse_days`, `reactivate.partial_defer_days`, `accounting.revenue_recognition`, `pause.billing`, `tax.registration_type`, `tax.vat.tax_point`, `tax.withholding.*`, `accounting.reseller_revenue_presentation`।

## ১৯. খোলা প্রশ্ন (ব্যবসায়িক ইনপুট ও হিসাবরক্ষক দরকার)
> হিসাবরক্ষকের জন্য প্রশ্ন, প্রস্তাব ও sign-off ফর্ম একসাথে: [15-decision-pack.md](15-decision-pack.md) অংশ ক।

1. VAT-এর আসল হার/নিয়ম ও ইনভয়েস ফরম্যাটের আইনি চাহিদা (Mushak)।
2. Late fee জরিমানায় VAT প্রযোজ্য কি না।
3. Consolidated ইনভয়েসে বিভিন্ন period-এর সংযোগ একত্র করার ব্যবসায়িক প্রত্যাশা।
4. রিসেলার ledger পোস্টিং (১১ অংশ) ও হিসাব-মডেল (একই ledger বনাম রিসেলার sub-ledger), VAT ইনভয়েস কে দেবে: হিসাবরক্ষকের পর্যালোচনা।
5. ~~Suspended অবস্থায় বিল চলতে থাকবে কি না~~ → সিদ্ধান্ত: `while_restricted` (disabled-এ বন্ধ)।
6. মাঝ-সাইকেলে terminate-এ অব্যবহৃত অংশ ফেরত নীতি।
7. আয় স্বীকৃতি (`UNEARNED_REVENUE`) ও VAT-এর tax point (issue বনাম পেমেন্ট): হিসাবরক্ষকের sign-off।
8. রিসেলার আয় gross বনাম net (`accounting.reseller_revenue_presentation`)।
9. উৎসে কর কর্তন (AIT/VDS): হার, কারা কাটে, সার্টিফিকেট ও সমন্বয়ের পোস্টিং।

---

## ২০. Recharge (Validity) মডেল: "বিল নেই, পেমেন্টে মেয়াদ বাড়ে"

> **প্রয়োজন:** কোনো ইনভয়েস/বিল হবে না। যে ১৫ তারিখে পেমেন্ট করবে, তার লাইন পরের মাসের ১৫ তারিখ পর্যন্ত চলবে। (আপনার বাক্যটি আমি এভাবে বুঝেছি, ভুল হলে জানান।)

### ২০.১ বিলিং টাইপ এখন তিনটি
| `billing.type` | ইনভয়েস | মেয়াদ কীভাবে | বকেয়া ধারণা |
|---|---|---|---|
| `postpaid` | সাইকেল শেষে | বিল দিলে চলে | আছে (overdue) |
| `prepaid_invoice` (আগের `prepaid`) | সাইকেল শুরুর আগে | ইনভয়েস পরিশোধে | আছে |
| **`recharge`** (নতুন) | **নেই** | **পেমেন্টে `expires_on` এগোয়** | নেই; আছে "মেয়াদ শেষ" |
Tenant, প্যাকেজ, রিসেলার, কাস্টমার বা সংযোগ স্তরে বাছা যায়। একই ISP-তে মিশ্র চলবে।

### ২০.২ মূল নিয়ম
- সংযোগের `expires_on` (DATE) = **শেষ সচল দিন, ওই দিন সহ** (`validity.expiry_inclusive`, ডিফল্ট true)।
- রিচার্জ হলে `expires_on` এক period (ডিফল্ট ১ মাস) এগোয়।
- মেয়াদ শেষ + grace পেরোলে `EvaluateExpiry` জব `validity_expired` hold বসায় (ladder: প্রথমে restricted)।
- রিচার্জে সাথে সাথে hold মুক্ত ও reactivate।

### ২০.৩ দুই ধাপ (পেমেন্ট → wallet → রিচার্জ)
আংশিক/অগ্রিম/একাধিক মাস একই পথে সামলাতে:
```
১. পেমেন্ট:   Dr CASH/BKASH           / Cr CUSTOMER_WALLET        (টাকা wallet-এ)
২. রিচার্জ:   Dr CUSTOMER_WALLET      / Cr REVENUE_SUBSCRIPTION (+ Cr VAT_PAYABLE)
              + recharges সারি, expires_on এগোনো, রসিদ
```
- ধাপ ২ স্বয়ংক্রিয় (`recharge.auto_apply = on_payment`) যদি wallet ≥ প্যাকেজ দাম (VAT সহ), আর **ধাপ ১-এর একই DB transaction-এ** (event consumer-এ নয়; §৭ নিয়ম)।
- কাস্টমারের একাধিক recharge সংযোগ থাকলে কোনটি আগে: `target_connection`, নইলে `payment.multi_connection.order` (সীমিত/বন্ধ আগে → নিকটতম মেয়াদ)।
- ভবিষ্যৎ মাসের অংশ (বহু-মাস রিচার্জ) `UNEARNED_REVENUE`-এ, মাসে মাসে স্বীকৃত (§৮.১)।
- ধাপ ২ না হলে (টাকা কম) অর্থ wallet-এ থাকে, SMS: "আরও ৳X লাগবে"।
- **ইনভয়েস নেই, কিন্তু রসিদ আছে** (VAT breakdown সহ)। রসিদ নম্বর `recharges.receipt_no`।

### ২০.৪ মেয়াদ গণনা
`validity.extend_from` (কোথা থেকে এগোবে):
| মান | নিয়ম |
|---|---|
| `current_expiry_if_active` (**ডিফল্ট, সিদ্ধান্ত নিশ্চিত**) | সংযোগ "active" থাকলে বর্তমান `expires_on` থেকে, না থাকলে পেমেন্টের তারিখ থেকে ("active"-এর সংজ্ঞা নিচে) |
| `payment_date` | সবসময় পেমেন্টের তারিখ থেকে (আগাম দিলে বাকি দিন হারায়) |
| `current_expiry` | সবসময় আগের `expires_on` থেকে (দেরিতে দিলেও মাঝের দিনগুলোর বিল ধরা হয়) |

**"active" মানে কী (`validity.grace_counts_as_active`, ডিফল্ট true):** লাইন তখনো **চালু** (service level full), grace বা promise চলাকালীনও; শুধু `expires_on ≥ আজ` নয়। অর্থাৎ:
- মেয়াদ বাকি থাকতে, বা grace/promise-এ (মেয়াদ শেষ কিন্তু লাইন চালু) দিলে → `expires_on` থেকে।
- লাইন restricted/disabled হওয়ার **পরে** দিলে → পেমেন্টের তারিখ থেকে, তবে **মেয়াদ শেষের পরে লাইন চালু থাকা দিনগুলো (grace/promise) নতুন period থেকে বাদ** (`validity.charge_served_lapse_days`, ডিফল্ট true)। অর্থাৎ কাস্টমার সেবা-পাওয়া দিনের দাম দেয়, বন্ধ থাকা দিনের দাম দেয় না।
কারণ: শুধু তারিখ দেখলে grace/promise-এর দিনগুলো ফ্রি হয়ে যেত, grace-এ দিলেও, আর লাইন কাটার ঠিক পরে দিলেও। প্রতি মাসে এভাবে দিলে বছরে ~২৪ দিন; promise (৩ দিন) যোগ হলে মাসে ~৫ দিন, ৳৫০০ প্যাকেজে কাস্টমার-প্রতি মাসে ~৳৮৩ লিক।

`validity.anchor_day` সংরক্ষিত, যাতে মাসের শেষ দিনের clamp-এ drift না হয় (৩১ জানু → ২৮ ফেব্রু, পরের ঠিক সময়ের রিচার্জ → ৩১ মার্চ)।

**জ্ঞাত আচরণ (+১ দিন):** নতুন বা lapse-পরের রিচার্জে period = পেমেন্টের দিন থেকে পরের মাসের একই দিন **inclusive** (১৫ ডিসে → ১৫ জানু = ৩২ দিন); নিয়মিত নবায়ন ৩১ দিন (১৬ জানু → ১৫ ফেব্রু)। এটা "১৫ তারিখে দিলে পরের মাসের ১৫ পর্যন্ত" নিয়মের স্বাভাবিক ফল, ইচ্ছাকৃতভাবে রাখা হয়েছে।

**উদাহরণ ৮ (আপনার নিয়ম):** প্যাকেজ ৳৫০০, বিল নেই, VAT ছাড়া ধরে।
- ১৫ ডিসেম্বর ২০২৬: ৳৫০০ পেমেন্ট → wallet ৫০০ → রিচার্জ → `expires_on = ১৫ জানুয়ারি ২০২৭`। লাইন ১৫ জানুয়ারি পর্যন্ত চলে।
- `grace_days = ০` হলে ১৬ জানুয়ারি ১০:০০-এর জবে restricted; `grace_days = ২` হলে ১৮ জানুয়ারি।

**উদাহরণ ৯ (আগাম):** `expires_on` ১৫ জানুয়ারি, কাস্টমার ১০ জানুয়ারি ৫০০ দিল।
- `current_expiry_if_active`: নতুন `expires_on` = ১৫ ফেব্রুয়ারি (৫ দিন হারায় না)।
- `payment_date`: ১০ ফেব্রুয়ারি।

**উদাহরণ ৯ক (grace-এ, লিক বন্ধ):** মেয়াদ ১৫ জানুয়ারি, grace ২, কাস্টমার ১৭ জানুয়ারি দিল (লাইন তখনো চালু)।
- `current_expiry_if_active` + `grace_counts_as_active = true`: "active", তাই `expires_on` = ১৫ ফেব্রুয়ারি (১৬–১৭ জানুয়ারির দাম ধরা)।
- `grace_counts_as_active = false` হলে ১৭ ফেব্রুয়ারি (২ দিন ফ্রি)।
- promise নিয়ে ২১ জানুয়ারি দিলেও (লাইন চালু ছিল) একই: ১৫ ফেব্রুয়ারি।

**উদাহরণ ১০ (দেরিতে):** মেয়াদ ১৫ জানুয়ারিতে শেষ, ১৮ জানুয়ারি restricted হয়েছে, ২০ জানুয়ারি ৫০০ দিল।
- `current_expiry_if_active`: লাইন সীমিত হয়ে গেছে (active নয়), তাই ২০ জানুয়ারি থেকে; কিন্তু মেয়াদ শেষের পরে ১৬–১৭ জানুয়ারি (grace) লাইন চালু ছিল, সেই ২ দিন বাদ → `expires_on` = ১৮ ফেব্রুয়ারি; সাথে সাথে reactivate। ১৮–১৯ জানুয়ারি (সীমিত) কাস্টমার সেবা পায়নি, তাই সেগুলোর দাম ধরা হয় না। (`charge_served_lapse_days = false` হলে ২০ ফেব্রুয়ারি, grace-এর ২ দিন ফ্রি।)
- `current_expiry`: ১৫ ফেব্রুয়ারি (মাঝের ৫ দিনের জন্য কার্যত বিল ধরা)।
- ISP চাইলে `validity.lapsed_fee_minor` (পুনঃসংযোগ ফি) যোগ করতে পারে।

**উদাহরণ ১১ (clamp):** ৩১ জানুয়ারি ২০২৭ পেমেন্ট → `expires_on` = ২৮ ফেব্রুয়ারি (২০২৭ লিপ বছর নয়)। সময়মতো পরের রিচার্জ → ৩১ মার্চ (anchor ৩১)।

**উদাহরণ ১২ (আংশিক):** প্যাকেজ ৫০০, কাস্টমার ৩০০ দিল → wallet ৩০০, রিচার্জ নেই, SMS "আরও ২০০ দিন"। পরে ২০০ দিল → wallet ৫০০ → রিচার্জ হলো; মেয়াদ গণনায় **তারিখ = যে পেমেন্টে রিচার্জ সম্পূর্ণ হলো**।

**উদাহরণ ১৩ (একাধিক মাস):** ১০০০ দিল, `validity.allow_multi_period = true` → ২ মাস, `expires_on` = ১৫ ফেব্রুয়ারি (১৫ ডিসেম্বর + ২ মাস)। বন্ধ থাকলে ১ মাস + ৫০০ wallet-এ।

### ২০.৫ প্যাকেজ বদল (recharge মডেলে)
`package_change.proration`-এর বাকি দিন = `expires_on − আজ`।
- `none` (ডিফল্ট): নতুন প্যাকেজ পরের রিচার্জ থেকে; বদল শুধু নেটওয়ার্ক profile-এ immediate বা মেয়াদশেষে (`package_change.mode`)।
- `charge_difference`: `(নতুন − পুরোনো) × বাকি দিন ÷ period দিন` wallet থেকে কেটে নেওয়া (না থাকলে পেমেন্ট চাওয়া)।
- `credit_unused`: পুরোনোর বাকি অংশ ক্রেডিট wallet-এ, নতুনটি নতুন তারিখ থেকে পূর্ণ রিচার্জ।

### ২০.৬ রিসেলার ও Recharge
- রিসেলারের "Recharge" বোতাম: কাস্টমারের মেয়াদ বাড়ায় আর রিসেলার wallet থেকে wholesale কাটে (`wholesale_deduct_on = activation`, এই মডেলে নাম recharge)। কাস্টমারের retail টাকা রিসেলার নিজের কাছে রাখে। এই পথে VAT কোন দামে (wholesale না retail) ও কে দেবে: §১১ "VAT ও হিসাব-মডেল"।
- Journal (এক ধাপে): Dr RESELLER_WALLET (wholesale) / Cr REVENUE_SUBSCRIPTION (wholesale)। কাস্টমার ISP-কে কিছু দেয়নি, তাই customer wallet বা margin payable স্পর্শ হয় না। রসিদে retail দাম দেখানো যায়, কিন্তু ISP-র রাজস্ব শুধু wholesale।
- ব্যালান্স কম হলে রিচার্জ আটকায় (`reseller.credit_limit_minor` পর্যন্ত ঋণাত্মক চলে)।
- কাস্টমার ISP-র bKash-এ দিলে (চ্যানেল B): ধাপ ১–২ সাধারণ নিয়মে; ISP নগদ পায়, রিসেলারের wallet-এ margin জমা।
> রিসেলার-রিচার্জের সঠিক journal হিসাবরক্ষক দিয়ে যাচাই করুন (১৯ নম্বর প্রশ্ন ৪)।

### ২০.৭ Suspension ও reminder
- **`EvaluateExpiry`** (ডিফল্ট ১০:০০, `suspend.time_of_day`): `expires_on + grace_days < আজ` এবং suspend নীতি অনুযায়ী (exemption/promise/ছুটি একই) → `validity_expired` hold → reevaluate (12 ডক)।
- Reminder সময়সূচি `sms.reminder.schedule` এখন **`expires_on`-এর সাপেক্ষে** (`-৩, -১, ০` দিন)।
- Promise-to-pay: `validity_expired` hold-এর `deferred_until` দিয়ে (একই `promises` টেবিল)। **`expires_on` কখনো বদলায় না**; বদলালে পরের রিচার্জ বাড়ানো তারিখ থেকে গুনে promise-এর দিন ফ্রি হয়ে যেত। promise-এ পেমেন্ট এলে লাইন চালু ছিল, তাই §২০.৪ অনুযায়ী আসল `expires_on` থেকে এগোয়।
- **ভবিষ্যৎ শক্তিশালীকরণ:** RADIUS চালু হলে `Expiration`/`Session-Timeout`-এর মাধ্যমে নেটওয়ার্ক নিজেই মেয়াদে থামাবে (আমাদের জব ব্যর্থ হলেও)।

### ২০.৮ স্কিমা পরিবর্তন
- `connections`: `expires_on DATE`, `valid_from DATE`, `validity_anchor_day TINYINT`; ইনডেক্স `(billing_type, expires_on, status)`।
- নতুন **`recharges`**: `connection_id, customer_id, package_id, period_start, period_end(expires_on), months, price_minor, vat_minor, total_minor, receipt_no(unique), journal_id, source (wallet|reseller|manual), policy_snapshot json, recharge_key = "conn:{id}:{period_start}", reversed_at, 🔑 active_recharge_key (reversed হলে NULL) unique, created_by`। উল্টানো রিচার্জ key ধরে রাখে না, তাই একই period আবার রিচার্জ করা যায়।
- ইনভয়েস টেবিল recharge-এ ব্যবহার হয় না; `GenerateInvoices` শুধু `postpaid` ও `prepaid_invoice` সংযোগ নেয়।
- রিপোর্ট: আয় journal থেকে একই থাকে; "রিচার্জ তালিকা" `recharges` থেকে।

### ২০.৯ UI প্রভাব
- Customer detail: "বকেয়া" এর বদলে **"মেয়াদ শেষ: ১৫ জানুয়ারি (২৫ দিন বাকি)"** ও **[রিচার্জ]** বোতাম (পরিমাণ = প্যাকেজ দাম, wallet ব্যালান্স দেখায়)।
- তালিকা ফিল্টার: **"আজ শেষ", "৩ দিনে শেষ", "মেয়াদ শেষ (Expired)"** (Previous Due/Full Paid এর সমতুল্য)।
- Collector অ্যাপ: লক্ষ্য তালিকা = মেয়াদ শেষ/শেষ হচ্ছে এমন কাস্টমার, আদায় = প্যাকেজ দাম।
- ড্যাশবোর্ড "আপনার করণীয়": আজ মেয়াদ শেষ হবে কতজন, অটো-রিচার্জ ব্যর্থ (টাকা কম)।

### ২০.১০ নতুন edge case
- রিচার্জের পর ভুল ধরা পড়লে (পেমেন্ট reversal): রিচার্জ বাতিল (`reversed_at`), `expires_on` আগের মানে; যদি এর মধ্যে সংযোগ চলেছে তবে `recharge.reversal_policy` (`rollback_expiry` / `keep_service_until_next_eval`)। সঠিক পেমেন্ট এলে একই period আবার রিচার্জ সম্ভব (`active_recharge_key`)।
- দুটো পেমেন্ট প্রায় একসাথে: wallet row lock; `active_recharge_key` unique দ্বিতীয় রিচার্জকে একই period-এ আটকায় (পরের period হিসেবে গণ্য)।
- মেয়াদ অনেক বছর এগোনো: `validity.max_advance_months` (ডিফল্ট ৩)।
- মূল্য পরিবর্তন: রিচার্জের মুহূর্তের দাম।
- মাইগ্রেশন: পুরোনো সফটওয়্যারের "expire date" থেকে `expires_on` ও কাস্টমারের `billing_type = recharge`; বকেয়া ধারণা নেই বলে opening balance সাধারণত শূন্য, wallet থাকলে wallet-এ।

### ২০.১১ টেস্ট (নতুন)
উদাহরণ ৮–১৩ ও ৯ক প্রতিটি; তিন `extend_from` মান × `grace_counts_as_active` × `charge_served_lapse_days` (grace-এ, promise-এ, restricted হওয়ার ঠিক পরে ও অনেক পরে পেমেন্ট; কোনো ক্রমেই সেবা-পাওয়া দিন ফ্রি নয়); clamp (২৮/২৯/৩০/৩১, লিপ বছর); আংশিক পেমেন্ট ক্রম; একযোগে দুই পেমেন্ট; রিচার্জ reversal ও একই period-এ পুনঃরিচার্জ; promise-এ `expires_on` অপরিবর্তিত; একাধিক recharge সংযোগে টাকার ক্রম; রিসেলার রিচার্জ credit_limit; `EvaluateExpiry` grace/promise/exemption; মিশ্র ISP (তিন বিলিং টাইপ একসাথে); বহু-মাস রিচার্জে মাসিক আয় স্বীকৃতি।

---

## ২১. Billing conversion (চলমান সংযোগের ধরন/সাইকেল বদল)
`billing_type`, `billing_cycle`, `billing_day`, `customers.billing_mode` কলামই সত্য (08 ডক)। tenant/প্যাকেজ/রিসেলার স্তরের setting বদলালে **শুধু নতুন সংযোগ** প্রভাবিত হয়; হাজার চলমান সংযোগ নীরবে রূপান্তর হয় না।
চলমান সংযোগ বদলাতে `BillingConversionService` (এক বা বাল্ক, অনুমোদন-সাপেক্ষ):
1. **প্রিভিউ:** প্রতি সংযোগে কী হবে (খোলা ইনভয়েস, wallet, নতুন মেয়াদ/period, প্রথম বিল)।
2. **invoice → recharge:** খোলা ইনভয়েস থাকে ও স্বাভাবিক নিয়মে আদায় হয় (বা নীতি অনুযায়ী wallet থেকে); `expires_on = paid_until` (পরিশোধিত শেষ দিন), না থাকলে রূপান্তরের দিন − ১ (অর্থাৎ রিচার্জ দরকার); `next_bill_date` বন্ধ।
3. **recharge → invoice:** বাকি মেয়াদের অংশ পরের ইনভয়েসে credit (বা prorate শুরু `expires_on + 1` থেকে); `paid_until = expires_on`।
4. **cycle/anchor বদল:** পুরোনো ও নতুন anchor-এর মাঝের অংশ একবার prorate।
5. কার্যকর তারিখ ভবিষ্যতে রাখা যায়; প্রতিটি রূপান্তর `connection_events` (`billing_converted`) ও audit-এ; ইভেন্ট `BillingConverted`।
