# কনফিগারেশন ক্যাটালগ

নীতি: **ব্যবসার নিয়ম কোডে hardcode নয়, settings-এ।** প্রতি ISP-র নিয়ম আলাদা (grace কত দিন, বিল কবে, রিসেলার কীভাবে কাজ করে…)। এই ডকে সেগুলো তালিকাভুক্ত, সাথে ডিফল্ট ও কোন স্তরে বদলানো যায়।
স্কিমা: [08-db-schema.md](08-db-schema.md) (`setting_definitions`, `setting_values`)

## ১. কনফিগারেশন মডেল
### স্কোপ ও অগ্রাধিকার (নির্দিষ্টটা জেতে)
```
connection > customer > package > reseller > pop > zone > branch > tenant > platform ডিফল্ট
```
পার্শ্ব-স্কোপ (উপরের শৃঙ্খলে মেশে না, শুধু যে setting ঘোষণা করে): `router` (নেটওয়ার্ক), `role` ও `user` (UI, সীমা)। `setting_values.scope_type` এই একই তালিকা (08 ডক)।
প্রতিটি setting-এর `scopes_allowed` থাকে (যেমন `suspend.grace_days`: connection, customer, package, reseller, tenant)।

### নিয়ম
1. **Registry:** `setting_definitions`-এ key, টাইপ, ডিফল্ট, বৈধ মান, অনুমোদিত স্কোপ, sensitive কি না।
2. **Effective-dated:** `setting_values.effective_from`। আজ বদলালে আগের ইনভয়েস/ঘটনা বদলায় না; নতুন মান ভবিষ্যৎ থেকে কার্যকর (বা নির্দিষ্ট তারিখ থেকে)।
3. **Snapshot:** ইনভয়েস তৈরির সময় প্রযোজ্য নিয়ম (billing_mode, VAT, ছাড়) ইনভয়েসে লিখে রাখা হয়, পরে settings বদলালেও অতীত ব্যাখ্যাযোগ্য।
4. **Validation:** টাইপ/সীমা যাচাই, অসম্ভব সমন্বয় ব্লক (যেমন grace > সাইকেল দৈর্ঘ্য সতর্কতা; অ্যাসিঙ্ক চ্যানেলে `reject` নীতি; `usage.retention_days` < আইনি সীমা)।
4a. **Materialized সেটিং:** `billing.type`, `billing.cycle`, `billing.mode` নতুন সংযোগ/কাস্টমার তৈরির সময় কলামে বসে (08 ডক)। পরে setting বদলালে **চলমান সংযোগ বদলায় না**; বদলাতে হলে "Billing conversion" অপারেশন (10 ডক §২১)।
5. **অডিট:** কে, কখন, কী থেকে কী বদলাল (`audit_logs`), বিলিং/suspension সংক্রান্ত বদলে নিশ্চিতকরণ।
6. **Preview/Simulation:** বিলিং বা suspension নিয়ম বদলানোর আগে "এই নিয়মে আজ কতজন প্রভাবিত হতেন" দেখানো (shadow parity-এর একই ইঞ্জিন)।
7. **ক্যাশ:** Redis, tenant+key; বদলালে invalidate।
8. **Permission:** setting গ্রুপ অনুযায়ী (`settings.billing.edit`, `settings.network.edit`)। Sensitive (গেটওয়ে secret) এনক্রিপ্টেড ও ম্যাস্ক করা।
9. **Import/Export:** পুরো কনফিগারেশন JSON হিসেবে এক্সপোর্ট/ইম্পোর্ট (নতুন tenant-এ টেমপ্লেট, ISP প্রোফাইল প্রিসেট)।

### প্রিসেট (Onboarding সহজ করতে)
- "সাধারণ হোম ISP (প্রিপেইড, ক্যালেন্ডার মাস)"
- "পোস্টপেইড সাইকেল ISP"
- "রিসেলার-নির্ভর ISP"
- "কর্পোরেট/কমার্শিয়াল"
নতুন ISP প্রিসেট বেছে নেয়, পরে একে একে বদলায়।

---

## ২. কনফিগারেশন তালিকা
(ডিফল্ট = প্রস্তাবিত। "স্কোপ" = কোথায় বদলানো যায়: T=tenant, B=branch, Z=zone/pop, R=reseller, P=package, C=customer, N=connection)

### ২.১ বিলিং
| Key | বিবরণ | মান | ডিফল্ট | স্কোপ |
|---|---|---|---|---|
| `billing.mode` | একাধিক সংযোগের ইনভয়েস (নতুন কাস্টমারের ডিফল্ট; materialized) | `per_connection` / `consolidated` | `per_connection` | T, R |
| `billing.type` | বিলিং ধরন (নতুন সংযোগের ডিফল্ট; materialized) | `prepaid_invoice` / `postpaid` / `recharge` (বিল নেই, পেমেন্টে মেয়াদ বাড়ে) | `prepaid_invoice` | T, P, R |
| `billing.cycle` | সাইকেল ধরন (নতুন সংযোগের ডিফল্ট; materialized) | `calendar_month` / `anniversary` / `custom_day` | `calendar_month` | T, P, R |
| `billing.cycle_day` | custom_day হলে দিন (১–২৮) | int | ১ | T |
| `billing.invoice_generate_days_before` | সাইকেল শুরুর কত দিন আগে ইনভয়েস | int | ৫ | T |
| `billing.due_day_offset` | ইনভয়েসের কত দিন পরে due | int | ১০ | T, P, R, C |
| `billing.proration.enabled` | মাসের মাঝে যোগ হলে আনুপাতিক বিল | bool | true | T, P, R |
| `billing.proration.method` | গণনা পদ্ধতি | `daily` / `half_month` / `full_month` / `free_until_next_cycle` | `daily` | T, P, R |
| `billing.proration.days_basis` | হর | `actual_days` / `30` | `actual_days` | T |
| `billing.first_invoice_includes` | প্রথম বিলে কী | connection_fee, device, advance | সব | T |
| `billing.connection_fee.default_minor` | সংযোগ ফি | amount | 0 | T, B, Z, P |
| `billing.late_fee.enabled` / `.type` / `.value` | দেরি জরিমানা (আলাদা `late_fee` ইনভয়েস; মূল ইনভয়েস অপরিবর্তিত) | bool / fixed / percent | false | T, P, R |
| `billing.late_fee.after_days` | কত দিন পর | int | ১০ | T |
| `billing.discount.max_percent_without_approval` | অনুমোদন ছাড়া সর্বোচ্চ ছাড় | % | ০ | T |
| `billing.discount.stackable` | একাধিক ছাড় একসাথে | bool | false | T |
| `billing.rounding` | রাউন্ডিং | `none` / `nearest_1` / `nearest_5` / `up` | `nearest_1` | T |
| `billing.min_invoice_minor` | ন্যূনতম বিল | amount | 0 | T |
| `billing.auto_apply_wallet` | নতুন ইনভয়েসে wallet স্বয়ংক্রিয় প্রয়োগ | bool | true | T, C |
| `billing.invoice_no_format` | ইনভয়েস নম্বর | pattern (`INV-{YYYY}{MM}-{SEQ:6}`) | ডিফল্ট | T |
| `billing.receipt_no_format` | রসিদ নম্বর | pattern | ডিফল্ট | T |
| `billing.postpaid.invoice_at` | পোস্টপেইড ইনভয়েস কখন | `cycle_end` / `cycle_start` | `cycle_end` | T, R, C |
| `billing.vat_rounding` | VAT রাউন্ডিং স্তর | `per_invoice` / `per_line` | `per_invoice` | T |
| `billing.terminate.refund_unused` | মাঝ-সাইকেলে terminate-এ অব্যবহৃত অংশ ফেরত | bool | false | T |
| `billing.suspended.continue_billing` | সীমিত/বন্ধ অবস্থায় নতুন ইনভয়েস | `always` / `while_restricted` / `never` | `while_restricted` (disabled ধাপে বিল বন্ধ, যাতে না-আসা আয়ে VAT জমে না) | T |
| `billing.terminate.unpaid_action` | terminate-এ অনাদায়ী ইনভয়েস | `write_off_proposal` / `credit_note` / `keep` | `write_off_proposal` | T |
| `pause.billing` | বিরতিতে ইনভয়েস-মডেলে বিল | `skip` (বিরতির দিন বাদ, ফেরার পরে prorate) / `continue` | `skip` | T |
| `billing.late_fee.vat` | জরিমানায় VAT | bool | false | T |
| `package_change.block_when_overdue` | বকেয়া থাকলে immediate বদল বন্ধ | bool | true | T |

### ২.১.১ Recharge (Validity) মডেল (`billing.type = recharge`)
| Key | বিবরণ | মান | ডিফল্ট | স্কোপ |
|---|---|---|---|---|
| `validity.period_months` | এক রিচার্জে কত মাস | int | ১ | T, P, R, N |
| `validity.extend_from` | কোথা থেকে মেয়াদ এগোবে | `current_expiry_if_active` / `payment_date` / `current_expiry` | `current_expiry_if_active` | T, R |
| `validity.grace_counts_as_active` | grace/promise চলাকালীন (লাইন তখনো চালু) পেমেন্ট "active" ধরা হবে, অর্থাৎ `expires_on` থেকে এগোবে | bool | true (নইলে grace/promise-এর দিন ফ্রি হয়ে যায়; 10 ডক §২০.৪) | T, R |
| `validity.charge_served_lapse_days` | লাইন কাটার পরে পেমেন্টে নতুন period পেমেন্টের দিন থেকে, কিন্তু মেয়াদ শেষের পরে লাইন চালু থাকা (grace/promise) দিনগুলো বাদ | bool | true | T, R |
| `validity.expiry_inclusive` | মেয়াদের দিন সহ সচল | bool | true | T |
| `validity.allow_multi_period` | বেশি দিলে একাধিক মাস | bool | false | T, R |
| `validity.max_advance_months` | সর্বোচ্চ কত মাস আগাম | int | ৩ | T |
| `validity.lapsed_fee_minor` | মেয়াদ শেষে suspend হলে পুনঃসংযোগ ফি | amount | ০ | T |
| `recharge.auto_apply` | wallet ≥ দাম হলে স্বয়ংক্রিয় রিচার্জ (পেমেন্টের **একই transaction-এ**) | `on_payment` / `manual` | `on_payment` | T, R |
| `recharge.reversal_policy` | রিচার্জ-পেমেন্ট reversal হলে | `rollback_expiry` / `keep_service_until_next_eval` | `keep_service_until_next_eval` | T |
(suspend সময় `suspend.grace_days`, reminder `sms.reminder.schedule` এখানে `expires_on`-এর সাপেক্ষে)

### ২.২ VAT ও কর
| Key | বিবরণ | মান | ডিফল্ট | স্কোপ |
|---|---|---|---|---|
| `tax.registration_type` | ISP-র কর-নিবন্ধন | `vat_registered` / `turnover_tax` / `not_registered` | `not_registered` (onboarding-এ ISP বসাবে) | T |
| `tax.vat.enabled` | VAT প্রযোজ্য; **true শুধু `vat_registered` হলে অনুমোদিত** (অনিবন্ধিত ISP ইনভয়েসে VAT আদায় দেখাবে না) | bool | false | T, P |
| `tax.vat.bin` | ISP-র BIN (চালানে ছাপা) | string | — | T |
| `tax.vat.rate_bp` | হার (basis points; ৫% = ৫০০) | int, effective-dated (`vat_rates`) | ISP/হিসাবরক্ষক নির্ধারিত; seed-এ কোনো হার অনুমান নয় | T |
| `tax.vat.tax_point` | VAT দায় কখন | `invoice` (ইস্যুতে; recharge-এ পেমেন্ট প্রয়োগে) / `earliest_of_invoice_or_payment` (wallet-এ অগ্রিম জমাতেও) | `invoice` (হিসাবরক্ষকের sign-off সাপেক্ষ; 15 ডক §ক.৩) | T |
| `tax.vat.mode` | মূল্যের সাথে সম্পর্ক | `inclusive` / `exclusive` | `exclusive` | T, P |
| `tax.vat.on_connection_fee` | ফি-তেও VAT | bool | true | T |
| `tax.show_on_invoice` | ইনভয়েসে VAT ব্রেকডাউন | bool | true | T |
| `tax.withholding.enabled` | কর্পোরেট কাস্টমারের উৎসে কর কর্তন (AIT/VDS) পেমেন্টে রেকর্ড করা যাবে (`payment_tax_deductions`) | bool | true | T |
| `tax.withholding.expected_ait_bp`, `.expected_vds_bp` | প্রত্যাশিত হার (শুধু যাচাই ও সতর্কতা; আসল কর্তন সার্টিফিকেট অনুযায়ী) | int | হিসাবরক্ষক নির্ধারিত | T |
| `tax.withholding.certificate_due_days` | সার্টিফিকেট কত দিনে না এলে অ্যালার্ট ও অপেক্ষমাণ তালিকা | int | ৩০ | T |

### ২.৩ পেমেন্ট ও Allocation
| Key | বিবরণ | মান | ডিফল্ট | স্কোপ |
|---|---|---|---|---|
| `payment.partial.policy` | আংশিক পেমেন্ট | `allow` / `min_percent` / `reject` | `allow` | T, R, P |
| `payment.partial.min_percent` | ন্যূনতম শতাংশ | int | ৫০ | T |
| `payment.allocation.order` | কোন ইনভয়েস আগে | `oldest_first` / `newest_first` / `specified` | `oldest_first` | T |
| `payment.multi_connection.order` | কাস্টমারের একাধিক সংযোগে (`target_connection` না থাকলে) টাকা কোথায় আগে | ক্রমের তালিকা | `restricted_first, nearest_expiry, oldest_invoice` | T |
| `payment.overpay.handling` | বেশি দিলে | `wallet` / `reject` / `refund_pending` | `wallet` | T |
> **চ্যানেল-নিয়ম:** `reject` ও `min_percent`-এর প্রত্যাখ্যান শুধু **সিঙ্ক চ্যানেলে** (কাউন্টার, collector, রিসেলার ক্যাশ), যেখানে টাকা নেওয়ার আগেই বলা যায়। অ্যাসিঙ্ক চ্যানেলে (gateway, SMS-forward, statement) টাকা এসে গেছে, তাই সবসময় wallet বা `refund_pending`।
| `payment.methods.enabled` | চালু পদ্ধতি | cash, bkash, nagad, rocket, bank, card | cash | T, B, R |
| `payment.gateway.fee_bearer` | গেটওয়ে ফি কে বহন | `customer` / `isp` | `isp` | T |
| `payment.gateway.fee_percent` | ফি % (customer বহন করলে যোগ) | decimal | ০ | T |
| `payment.trx.auto_match` | TrxID/SMS অটো-ম্যাচ | bool | true | T |
| `payment.trx.auto_match_threshold` | অটো-ম্যাচের ন্যূনতম confidence | % | ৯৫ | T |
| `payment.trx.match_keys` | ম্যাচের উপায় | phone, amount, ref_code | phone+amount | T |
| `payment.trx.max_age_hours` | **কাস্টমার claim-এ** কত পুরোনো TrxID গ্রহণ (প্রকৃত টাকার প্রমাণ: SMS/statement/gateway কখনো বয়সের কারণে বাদ নয়, শুধু ফ্ল্যাগ) | int | ৭২ | T |
| `payment.manual.edit_window_hours` | ম্যানুয়াল পেমেন্ট সংশোধন/বাতিলের সময়সীমা | int | ২৪ | T |
| `payment.refund.approval_above_minor` | এর ওপরে refund-এ অনুমোদন | amount | ০ | T |
| `payment.receipt.auto_sms` | পেমেন্টে রসিদ SMS | bool | true | T |
| `payment.backdate.allowed_days` | পেছনের তারিখে এন্ট্রি | int | ০ | T |
| `payment.intent.ttl_minutes` | অনলাইন পেমেন্ট intent-এর মেয়াদ | int | ৩০ | T |
| `payment.intent.reuse_window_min` | একই intent পুনঃব্যবহারের সময় (ডাবল ক্লিক) | int | ৫ | T |
| `payment.intent.amount_mismatch` | প্রকৃত amount ভিন্ন হলে | `accept_actual` / `needs_review` | `accept_actual` | T |
| `payment.claim.enabled` | কাস্টমার "আমি পেমেন্ট করেছি" দাবি | bool | true | T |
| `payment.claim.ttl_hours` | দাবির মেয়াদ | int | ৭২ | T |
| `payment.claim.grant_temporary_days` | দাবি অপেক্ষমাণ থাকাকালীন সাময়িক চালু | int | ০ | T |
| `payment.trx.auto_apply_max_minor` | এর বেশি amount স্বয়ংক্রিয় নয় | amount | প্যাকেজ মূল্যের ৩ গুণ | T |
| `payment.trx.amount_tolerance_minor` | amount মেলানোর সহনশীলতা | amount | ০ | T |
| `payment.manual.trx_verification` | ম্যানুয়াল TrxID এন্ট্রির যাচাই | `off` / `flag` / `hold` | `flag` | T |
| `payment.unverified.max_age_hours` | যাচাই না হওয়া পেমেন্টের সীমা | int | ৭২ | T |
| `payment.sms_forwarder.allowed_senders` | অনুমোদিত SMS প্রেরক | list | bKash, NAGAD | T |
| `payment.sms_forwarder.balance_chain` | ব্যালান্স-চেইন যাচাই (আগের ব্যালান্স ± amount = নতুন); ভাঙলে কী | `enforce` (ঐ নম্বরে auto-apply স্থগিত + owner অ্যালার্ট) / `flag` / `off` | `enforce` | T |
| `payment.statement.reminder_days` | owner-কে স্টেটমেন্ট আপলোডের অনুস্মারক (পার্সোনাল নম্বর) | int | ৩০ | T |
| `payment.refund.after_recharge` | রিচার্জের পরে refund | `rollback_expiry` / `deduct_wallet` / `manual` | `manual` | T |
| `payment.reconcile.provider_pull` | প্রদানকারী রিপোর্ট স্বয়ংক্রিয় আনা | bool | false | T |

### ২.৪ Due, Grace ও Suspension
| Key | বিবরণ | মান | ডিফল্ট | স্কোপ |
|---|---|---|---|---|
| `suspend.enabled` | অটো suspend | bool | true | T, R, C, N |
| `suspend.grace_days` | due-এর পরে অতিরিক্ত সময় | int | ২ | T, P, R, C, N |
| `suspend.time_of_day` | কোন সময়ে suspend জব | HH:MM | ১০:০০ (অফিস সময়ে: সাপোর্ট ও পেমেন্ট ডেস্ক প্রস্তুত, SMS quiet hours-এ আটকায় না, held ব্যাচ অনুমোদন সম্ভব) | T |
| `suspend.min_due_minor` | এর কম বকেয়ায় suspend নয় | amount | ০ | T |
| `suspend.action` | **preset শর্টকাট** (`suspend.escalation`-এ মান বসায়, আলাদা নিয়ম নয়) | `disable_secret` / `restricted_profile` / `both` | `both` | T, R, N |
| `suspend.disconnect_session` | সেশন কাটা | bool | true | T |
| `suspend.escalation` | ladder-এর **একমাত্র উৎস** (`restricted` → `disabled`) | list `[{after_days, level}]` | restricted (০ দিন), disabled (৭ দিন) | T, R, C, N |
| `suspend.terminate_notice_days` | disabled হওয়ার কত দিন পরে terminate-প্রার্থী (terminate নীতির একমাত্র দিন-গণনা) | int | ৬০ | T |
| `suspend.mode` | কার্যকর বা শুধু বিজ্ঞপ্তি | `enforce` / `notify_only` | `enforce` | T, P, C |
| `suspend.scope` | একাধিক সংযোগে কাটার পরিধি | `connection` / `customer` | `connection` | T |
| `suspend.blast_radius.mode` | এক রানে কত নতুন সীমিত হলে অনুমোদন লাগবে | `baseline` (গত ৩ সাইকেলের একই দিনের গড়ের তুলনা) / `fixed_percent` | `baseline` | T |
| `suspend.blast_radius.tolerance_percent` | baseline থেকে কত % বেশি হলে held | % | ৩০ | T |
| `suspend.max_batch_percent` | `fixed_percent` মোডে সর্বোচ্চ % (এবং ইতিহাস না থাকলে প্রথম ৩ সাইকেলে) | % | ১০ | T |
| `suspend.max_per_run` | পরম সংখ্যা-সীমা (অতিক্রমে অনুমোদন) | int | off | T |
| `suspend.preview_notify` | আগের দিন তালিকা জানানো | bool | true | T |
| `suspend.pause_when_ingestion_unhealthy` | পেমেন্ট ইনজেস্ট অস্বাস্থ্যকর হলে suspend বন্ধ | bool | true | T |
| `suspend.ingestion_gate.scope` | gate কাদের ওপর | `per_money_account` (শুধু ঐ নম্বরে যারা দেয়) / `tenant` | `per_money_account` | T |
| `suspend.ingestion_gate.max_pause_hours` | gate সর্বোচ্চ কতক্ষণ suspend আটকাবে; তারপর owner-এর স্পষ্ট সিদ্ধান্ত | int | ৪৮ | T |
| `suspend.skip_if_unmatched_candidate` | সম্ভাব্য unmatched পেমেন্ট থাকলে বাদ | bool | true | T |
| `suspend.unmatched_skip.max_runs` | একই কাস্টমার কত রান পর্যন্ত বাদ | int | ২ | T |
| `suspend.require_warning_sent` | pre-restrict সতর্ক SMS পাঠানো না গেলে (ক্রেডিট/gateway) সেই রানে বাদ (সর্বোচ্চ ২ রান, তারপর owner অ্যালার্ট) | bool | true | T |
| `suspend.pause_during_outage` | নেটওয়ার্ক outage-এর সময় suspend বন্ধ | bool | true | T |
| `network.verify_after_apply` | কমান্ডের পর রাউটারে যাচাই | bool | true | T |
| `network.reconcile.on_external_change` | রাউটারে **বাইরের** হাতে-করা পরিবর্তনে (cutover-এর পরে, `write_owner = new`) | `revert` / `adopt` / `alert_only` | `revert` (hold থাকা সংযোগ হাতে enable করা = দুর্নীতির পথ); shadow/legacy রাউটারে কখনো revert নয় | T, router |
| `network.reconcile.unknown_secret` | রাউটারে এমন secret/সেশন যা আমাদের DB-তে নেই | `alert` / `disable` | `alert` (owner-এর দৈনিক রিপোর্টে) | T, router |
| `network.reconcile.report_to` | বাহ্যিক পরিবর্তন রিপোর্ট কাকে | roles | owner (যে স্টাফ পরিবর্তন করতে পারে তাকে নয়) | T |
| `pause.max_days` / `pause.fee_minor` / `pause.extend_validity` | কাস্টমার বিরতি | int / amount / bool | ৩০ / ০ / false | T |
| `terminate.auto` / `terminate.reinstate_days` | terminate স্বয়ংক্রিয় (`suspend.terminate_notice_days` পরে) ও পুনরুদ্ধারের সময় | bool / int | false / ৩০ | T |
| `suspend.exempt` | ছাড় **শুধু `suspension_exemptions` রেকর্ডে** (কারণ, মেয়াদ, `service.exempt` অনুমতি); customer tag দিয়ে নয় | — | — | — |
| `suspend.weekdays_off` | নির্দিষ্ট দিনে suspend নয় (যেমন ছুটি) | days/dates | খালি | T |
| `suspend.warn_before_hours` | suspend-এর আগে SMS | int | ২৪ | T |
| `suspend.reseller_balance_low_action` | রিসেলার ব্যালান্স কমলে | `warn` / `block_new` / `suspend_customers` | `block_new` | T, R |
| `promise.enabled` | promise-to-pay (hold-এর `deferred_until`; `expires_on` বদলায় না) | bool | true | T |
| `promise.max_days` / `.max_per_month` | সীমা | int | ৩ / ২ | T, R |
| `promise.roles` | কে দিতে পারবে | roles | support | T |
| `reactivate.auto` | পেমেন্টে অটো চালু | bool | true | T |
| `reactivate.required_paid` | কতটা পরিশোধে চালু | `full` / `min_percent` / `any` | `full` | T, R |
| `reactivate.partial_defer_days` | `min_percent`/`any`-এ আংশিক পেমেন্টের পরে কত দিন আবার সীমিত নয় (নইলে পরের রানে ফ্ল্যাপিং) | int | ৭ | T, R |
| `reactivate.fee_minor` | পুনঃসংযোগ ফি (চালুর শর্তে যোগ হয়; পেমেন্টের আগে কাস্টমারকে দেখানো) | amount | ০ | T |
| `reactivate.priority` | reactivation কমান্ডের queue | `network-high` | `network-high` | platform |

### ২.৫ প্যাকেজ বদল
| Key | বিবরণ | মান | ডিফল্ট | স্কোপ |
|---|---|---|---|---|
| `package_change.modes_allowed` | অনুমোদিত মোড | `immediate`, `next_cycle` | উভয় | T, R |
| `package_change.upgrade.mode` | আপগ্রেডের ডিফল্ট | immediate/next_cycle | immediate | T |
| `package_change.downgrade.mode` | ডাউনগ্রেডের ডিফল্ট | immediate/next_cycle | next_cycle | T |
| `package_change.proration` | immediate-এ হিসাব | `credit_unused` / `charge_difference` / `none` | `charge_difference` | T |
| `package_change.fee_minor` | বদল ফি | amount | ০ | T |
| `package_change.min_interval_days` | পরপর বদলের ন্যূনতম বিরতি | int | ৭ | T |
| `package_change.by_customer` | কাস্টমার নিজে পোর্টালে | bool | true | T |

### ২.৬ রিসেলার
| Key | বিবরণ | মান | ডিফল্ট | স্কোপ |
|---|---|---|---|---|
| `reseller.collection_mode` | কাস্টমারের পেমেন্ট কোথায় | `reseller_wallet` / `wholesale_prepaid` / `isp_direct` | `reseller_wallet` | T, R |
| `reseller.wholesale_deduct_on` | wholesale কখন কাটা (`invoice` হলে `RESELLER_WHOLESALE_CLEARING`-এ, AR-এ নয়) | `invoice` / `payment` / `activation` | `invoice` | T, R |
| `reseller.credit_limit_minor` | ব্যালান্স কতটা নিচে যেতে পারবে | amount | ০ | R |
| `reseller.low_balance_threshold_minor` | সতর্কতা সীমা | amount | ৫০০০ | R |
| `reseller.commission.type/value` | কমিশন | percent / per_user / margin | margin | R |
| `reseller.commission.on` | কখন accrue | `payment` / `invoice` | `payment` | T |
| `reseller.sub_reseller.enabled` / `.max_depth` | বহুস্তর | bool/int | true / ২ | T |
| `reseller.can_set_price` | নিজে বিক্রয়মূল্য ঠিক | bool, min/max | true | R |
| `reseller.can_create_customer` / `.can_suspend` / `.can_view_reports` | ক্ষমতা | bool | true | R |
| `reseller.branding.enabled` | নিজস্ব ব্র্যান্ড/SMS নাম | bool | false | R |
| `reseller.settlement.cycle` | settlement | weekly/monthly/manual | monthly | R |

### ২.৭ নোটিফিকেশন ও SMS
| Key | বিবরণ | মান | ডিফল্ট | স্কোপ |
|---|---|---|---|---|
| `sms.enabled` | মোট SMS | bool | true | T |
| `sms.events` | কোন ঘটনায় SMS (due_reminder, payment, suspend, reactivate, outage, welcome, expiry) | প্রতিটির on/off ও টেমপ্লেট | বেশিরভাগ on | T, R |
| `sms.reminder.schedule` | রিমাইন্ডার কবে | days relative (`-3,-1,0,+2`) | `-3,-1,0` | T, R |
| `sms.quiet_hours` | নিষ্ক্রিয় সময়, **শুধু `reminder` ও `promo` ক্যাটাগরিতে**; `otp` ও `transactional` (রসিদ, লাইন চালু/বন্ধ) সবসময় তাৎক্ষণিক | HH:MM–HH:MM | ২২:০০–০৮:০০ | T |
| `sms.otp_reserve_credits` | OTP-র জন্য সংরক্ষিত ন্যূনতম ক্রেডিট (এর নিচে reminder/promo বন্ধ) | int | ৫০ | T |
| `sms.language` | ভাষা | bn / en / customer_pref | bn | T, C |
| `sms.gateway` / `.sender_id` / `.masking` | গেটওয়ে ও সেন্ডার | | প্ল্যাটফর্ম | T |
| `sms.fallback_gateway` | ব্যর্থ হলে | gateway | খালি | T |
| `sms.low_credit_alert` | কম ক্রেডিটে সতর্কতা | int | ১০০ | T |
| `sms.max_per_customer_per_day` | সীমা | int | ৫ | T |
| `notify.channels` | চ্যানেল (sms, whatsapp, push) | list | sms | T |

### ২.৮ নেটওয়ার্ক ও অটোমেশন
| Key | বিবরণ | মান | ডিফল্ট | স্কোপ |
|---|---|---|---|---|
| `network.router.connectivity` | রাউটারে পৌঁছানোর পথ | `vpn` / `public_api` (শুধু API-SSL + আমাদের স্থির egress IP allowlist) | `vpn` | router |
| `network.restricted_profile` | walled garden প্রোফাইল | profile ref | সিস্টেম | T, router |
| `network.walled_garden.allow` | অনুমোদিত ডোমেইন (পেমেন্ট গেটওয়ে ইত্যাদি) | list | gateway domains | T |
| `network.command.retry_max` / `.backoff` | retry | int / seconds | ৫ / exp | T |
| `network.command.timeout_sec` | টাইমআউট | int | ১০ | router |
| `network.circuit_breaker.threshold` | কত ব্যর্থতায় থামা | int | ৫ | router |
| `network.reconcile.interval_min` | মেলানোর ব্যবধান | int | ১৫ | T |
| `network.reconcile.auto_fix` | **আমাদের নিজের** ব্যর্থ/অসম্পূর্ণ কমান্ডের drift নিজে ঠিক (বাহ্যিক পরিবর্তনের নীতি `on_external_change`) | bool | true | T |
| `network.session.disconnect_on_package_change` | বদলে সেশন কাটা | bool | true | T |
| `network.mac_bind.default` | MAC বাইন্ড | bool | false | T, P |
| `network.profile_naming` | রাউটারে profile নাম | pattern | `{package_code}` | T |
| `network.onu.weak_signal_dbm` | দুর্বল সিগন্যাল সীমা | dBm | −27 | T |
| `network.outage.auto_detect` / `.threshold_percent` / `.auto_sms` | mass-outage শনাক্ত | bool/%/bool | true / ২০ / false | T |
| `network.outage.auto_credit` | outage-এ স্বয়ংক্রিয় ছাড় | `off` / `days` | off | T |
| `network.write_owner` / `.mode` | লেখার মালিক ও shadow (migration) | router স্তরে | normal | router |

### ২.৯ Usage ডেটা
| Key | বিবরণ | মান | ডিফল্ট | স্কোপ |
|---|---|---|---|---|
| `usage.collection_level` | aggregate-এর স্তর (`session_history` সবসময় চলে, বন্ধ করা যায় না) | `sessions_only` / `daily` / `hourly` | `daily` | T |
| `usage.retention_days` | aggregate কতদিন রাখা | int | ১৮০ | T |
| `compliance.ip_log_retention_days` | `session_history` (IP ↔ user ↔ সময়) কতদিন; tenant বাড়াতে পারে, নামাতে পারে না | int | ৩৬৫ (প্রস্তাব; আইনি sign-off সাপেক্ষ, roadmap ব্লকার #২৩, 15 ডক §খ.১) | platform (লক ন্যূনতম) |
| `compliance.ip_log_live_days` | এর পরে `session_history` আর্কাইভে (সংকুচিত, এনক্রিপ্টেড; অনুরোধে ফেরত) | int | ১৮০ | platform |
| `compliance.nat_log_mode` | NAT-এর পেছনের কাস্টমার কীভাবে শনাক্ত | `public_ip` / `deterministic` (`cgnat_mappings`) / `external_syslog` (ISP-র নিজের লগ) | onboarding-এ জরিপ অনুযায়ী (ব্লকার #২৯, 15 ডক §খ.৩) | router |
| `usage.fup.enabled` / `.threshold_gb` / `.action_profile` | FUP | bool/int/profile | false | P |

### ২.১০ কাস্টমার ও KYC
| Key | বিবরণ | মান | ডিফল্ট | স্কোপ |
|---|---|---|---|---|
| `customer.id_format` | কাস্টমার ID | pattern (`{BRANCH}{SEQ:5}`) | `{SEQ:6}` | T |
| `customer.required_fields` | বাধ্যতামূলক ফিল্ড | name, phone, address, nid, photo, gps | name, phone, address | T, R |
| `customer.nid.required` | NID বাধ্যতামূলক | bool | false | T |
| `customer.phone.unique` | ফোন ইউনিক | bool | false (একই পরিবারে একাধিক) | T |
| `customer.username.format` | PPPoE username নিয়ম (tenant-wide unique) | pattern | `{code}` বা ম্যানুয়াল | T |
| `customer.password.generate` | পাসওয়ার্ড (ফোন নম্বর পাসওয়ার্ড নিষিদ্ধ: নম্বর জানলেই অন্যের লাইন ব্যবহার সম্ভব) | random / manual | random | T |
| `customer.activation.requires_approval` | নতুন কাস্টমারে অনুমোদন | bool | false | T, R |
| `customer.portal.login` | পোর্টাল লগইন | `otp` / `password` | `otp` | T |
| `customer.referral.enabled` / `.reward_minor` | রেফারেল | bool/amount | false | T |

### ২.১১ কালেকশন (ফিল্ড)
| Key | বিবরণ | মান | ডিফল্ট | স্কোপ |
|---|---|---|---|---|
| `collector.settlement.cycle` | settlement ব্যবধান | `daily` / `weekly` | `daily` | T |
| `collector.settlement.tolerance_minor` | অমিলের সহনশীলতা | amount | ০ | T |
| `collector.offline.max_hours` | অফলাইনে কতক্ষণ | int | ৭২ | T |
| `collector.receipt.method` | রসিদ | sms / print / both | sms | T |
| `collector.can_give_discount` | ছাড় দিতে পারবে | bool | false | role |
| `collector.cash_limit_minor` | হাতে নগদ সীমা (ledger-এর `collector_cash` money account থেকে গণনা) | amount | off | T, user |
| `teller.session.required` | কাউন্টারে নগদ নিতে খোলা teller session বাধ্যতামূলক | bool | true | T |
| `teller.settlement.cycle` | কাউন্টার ক্যাশ settlement | `daily` / `per_session` | `daily` | T |

### ২.১২ সাপোর্ট ও টাস্ক
| Key | বিবরণ | মান | ডিফল্ট | স্কোপ |
|---|---|---|---|---|
| `ticket.sla.first_response_min` / `.resolve_min` | SLA (priority অনুযায়ী) | int | ৩০ / ২৪০ | T |
| `ticket.auto_assign` | অটো অ্যাসাইন | `off` / `round_robin` / `by_zone` | `by_zone` | T |
| `ticket.notify_customer` | স্ট্যাটাস বদলে SMS | bool | true | T |
| `ticket.categories` | ক্যাটাগরি তালিকা | list | সিস্টেম | T |

### ২.১৩ অ্যাকাউন্টিং ও রিপোর্ট
| Key | বিবরণ | মান | ডিফল্ট | স্কোপ |
|---|---|---|---|---|
| `accounting.fiscal_year_start` | অর্থবছর শুরু | MM-DD | ০৭-০১ | T |
| `accounting.revenue_recognition` | আয় কখন স্বীকৃত | `service_period` (অগ্রিম ইনভয়েস/রিচার্জ `UNEARNED_REVENUE`-এ, period শুরুতে REVENUE) / `on_issue` | `service_period` (হিসাবরক্ষকের sign-off সাপেক্ষ) | T |
| `accounting.reseller_revenue_presentation` | এজেন্ট-রিসেলারের কাস্টমারের আয় | `gross` (REVENUE = retail; margin `RESELLER_COMMISSION_EXPENSE`) / `net` (REVENUE = wholesale) | `gross` (ISP principal; হিসাবরক্ষকের sign-off সাপেক্ষ, 15 ডক §ক.৪) | T |
| `accounting.period_lock` | বন্ধ হওয়া মাসে এন্ট্রি নিষেধ | bool + তারিখ | off | T |
| `accounting.expense.approval_above_minor` | খরচে অনুমোদন | amount | off | T |
| `report.business_day_cutoff` | দিন গণনার সময় | HH:MM | ০০:০০ | T |
| `target.metrics` | ব্যবসায়িক টার্গেটের মাপ | list | new_customers, collection | T |

### ২.১৪ ইউআই ও লোকালাইজেশন
| Key | বিবরণ | মান | ডিফল্ট | স্কোপ |
|---|---|---|---|---|
| `ui.language` | ভাষা | bn / en | bn | T, user |
| `ui.numerals` | সংখ্যা | `bn` / `en` | `en` | T, user |
| `ui.date_format` | তারিখ ফরম্যাট | pattern | `DD/MM/YYYY` | T |
| `ui.currency_symbol_position` | ৳ চিহ্ন | before/after | before | T |
| `ui.dashboard.widgets` | ড্যাশবোর্ড উইজেট | list | ডিফল্ট | T, role, user |
| `ui.theme` | থিম | light/dark/auto | light | user |
| `ui.density` | টেবিলের ঘনত্ব | compact/comfortable | compact (ডেস্কটপ), comfortable (touch) | user |
| `ui.font_scale` | বড় লেখা মোড (পুরো অ্যাপ) | 100/112/125 (%) | 100 | user |
| `branding.logo/domain/receipt_footer` | white-label | | প্ল্যাটফর্ম | T, R |
| `branding.accent` | primary রঙ (ইচ্ছামতো hex নয়; preset-গুলো AA-তে পরীক্ষিত, 05 ডক §৩.৭) | `indigo|blue|teal|green|purple|magenta|orange|slate` | indigo | T, R |
| `ui.mask_phone_for_roles` | কোন রোলে ফোন আংশিক গোপন | roles | operator | T |

### ২.১৫ নিরাপত্তা ও অ্যাক্সেস
| Key | বিবরণ | মান | ডিফল্ট | স্কোপ |
|---|---|---|---|---|
| `security.2fa.required_roles` | 2FA বাধ্যতামূলক | roles | admin | T |
| `security.session.timeout_min` | সেশন টাইমআউট | int | ৩০ | T |
| `security.step_up.window_min` | step-up পুনঃযাচাইয়ের জানালা | int | ৫ | T |
| `security.reveal_secret.enabled` | স্টাফ PPPoE পাসওয়ার্ড দেখতে পারবে (নইলে শুধু reset) | bool | false | T |
| `security.dormant_disable_days` | নিষ্ক্রিয় ইউজার স্বয়ংক্রিয় বন্ধ | int | ৯০ | T |
| `security.approval.expiry_hours` | অনুমোদন-অনুরোধের মেয়াদ | int | ২৪ | T |
| `security.approval.dual_actions` | দ্বৈত অনুমোদনের কাজ | list | abuse_legal, বড় write-off, cutover | T |
| `security.approval.sole_owner_self_approve` | যোগ্য দ্বিতীয় approver না থাকলে (এক-ব্যক্তি ISP) owner নিজে অনুমোদন: step-up + কারণ + audit + সাপ্তাহিক সারাংশ | bool | true | T |
| `security.device_binding.required_roles` | ডিভাইস নিবন্ধন বাধ্যতামূলক | roles | collector, technician | T |
| `security.collector.offline_cache` | অফলাইন ক্যাশে কী রাখা যাবে | `assigned_only` / `off` | `assigned_only` | T |
| `customer.portal.show_pppoe_password` | পোর্টালে PPPoE পাসওয়ার্ড দেখানো (OTP step-up সহ) | bool | false | T |
| রোল লিমিট | `role_limits` টেবিলে (ছাড়, refund, promise ইত্যাদি) | | টেমপ্লেট | role |
| `security.ip_allowlist` | অ্যাডমিনের IP সীমা | list | off | T |
| `security.password.policy` | পাসওয়ার্ড নীতি | min length ইত্যাদি | ৮+ | T |
| `security.bulk_action.confirm_threshold` | এর বেশি রেকর্ডে অতিরিক্ত নিশ্চিতকরণ | int | ২০ | T |
| `security.export.roles` | কে এক্সপোর্ট পারবে | roles | admin | T |
| `audit.retention_months` | অডিট রাখা | int | ২৪ | T |

### ২.১৫.১ API ও ইন্টিগ্রেশন
| Key | বিবরণ | মান | ডিফল্ট | স্কোপ |
|---|---|---|---|---|
| `api.idempotency.ttl_hours` | Idempotency key সংরক্ষণ | int | ১৬৮ | platform |
| `api.rate_limits.*` | সারফেস অনুযায়ী সীমা | int/মিনিট | 14 ডক §২.৮ | platform, T |
| `api.min_app_version.collector` / `.technician` | অ্যাপ ন্যূনতম সংস্করণ (নিচে `426`) | semver | প্রথম রিলিজ | platform |
| `realtime.enabled` | WebSocket রিয়েলটাইম | bool | true | T |
| `webhook.outbound.enabled` | ISP-র নিজস্ব ইন্টিগ্রেশনে ইভেন্ট পাঠানো | bool | false | T |
| `events.retention_days` | প্রসেসড outbox/processed_events রাখা | int | ৩০ | platform |

### ২.১৬ SaaS (Central, শুধু আপনার জন্য)
| Key | বিবরণ | ডিফল্ট |
|---|---|---|
| `saas.trial_days` | ট্রায়াল | ১৪ |
| `saas.grace_days_before_readonly` | বকেয়া হলে read-only-এর আগে | ৭ |
| `saas.readonly.allowed_actions` | read-only-তে আর কী চলবে (টাকা-প্রবেশের পথ এই তালিকার বাইরে, সবসময় খোলা; §৩ নিয়ম ৯) | রিপোর্ট, সাপোর্ট; নতুন কাস্টমার নয় |
| `saas.never_cut_customer_lines` | end-customer-এর লাইন কাটা হবে না | **লক করা (non-configurable)** |
| `saas.sms.rate_per_credit` | SMS মূল্য | |
| `saas.limits.*` | প্ল্যান অনুযায়ী রাউটার/স্টাফ/কাস্টমার সীমা | প্ল্যান |
| feature flags | ফিচার অন/অফ প্রতি tenant | |

---

## ৩. যা কনফিগারযোগ্য নয় (লক করা)
এগুলো ব্যবহারকারী বদলাতে পারবে না, কারণ বদলালে হিসাব/নিরাপত্তা ভাঙে:
1. Ledger double-entry ও append-only; আর্থিক রেকর্ড মোছা (reversal মাত্র)।
2. Idempotency কী ও unique বাধা।
3. Audit log বন্ধ করা (অন্তত আর্থিক ও নেটওয়ার্ক ঘটনায়)।
4. Tenant isolation।
5. Secret এনক্রিপশন।
6. টাকা মুদ্রার নিয়ম (BDT, পয়সা একক)।
7. Business logic থেকে সরাসরি router কল নিষেধ (সব কিছু command queue দিয়ে)।
8. SaaS read-only মোডে end-customer-এর লাইন কাটা নিষেধ।
9. SaaS read-only মোডেও **টাকা-প্রবেশ ও reactivation সবসময় খোলা** (পেমেন্ট নেওয়া, ম্যাচ, claim, রিচার্জ, লাইন চালু); নইলে টাকা দেওয়া কাস্টমার পরোক্ষে কাটা যায়।
10. **Fail-open:** প্ল্যাটফর্ম, queue বা রাউটার-সংযোগ ডাউন থাকলে কোনো লাইন কাটা হয় না (নতুন suspend থামে, রাউটার যেমন আছে তেমন)।
11. `session_history` (IP লগ) বন্ধ বা আইনি retention-এর নিচে নামানো নিষেধ।
12. Shadow মোডে কোনো বাহ্যিক side-effect (SMS, gateway, router write) নেই।
13. সব ledger পোস্টিং মূল transaction-এর ভেতরে; event consumer আর্থিক পোস্টিং করে না।

## ৪. নিরাপদ পরিবর্তনের নিয়ম (Config governance)
- **ঝুঁকিপূর্ণ setting** (suspend, billing, VAT, allocation): বদলানোর আগে impact preview + দ্বিতীয় নিশ্চিতকরণ + কার্যকর তারিখ।
- **Rollback:** আগের মান এক ক্লিকে ফেরানো (পুরোনো মান effective_from সহ আবার)।
- **Bulk override** (রিসেলার/প্যাকেজ-ওয়াইজ) স্পষ্ট তালিকা সহ, সংখ্যা দেখিয়ে।
- **Config drift রিপোর্ট:** কোন কাস্টমারে tenant ডিফল্ট থেকে ভিন্ন মান আছে (যাতে ভুলে যাওয়া override না থাকে)।
- **Suspension-ছাড় রিপোর্ট:** কাস্টমার/সংযোগ-স্তরে `suspend.enabled=false`, `suspend.mode=notify_only` বা সক্রিয় `suspension_exemptions`, কে দিল ও কবে শেষ; মাসিক owner-কে।

## ৫. বাস্তবায়ন নির্দেশ
- অ্যাপে একটি `SettingsResolver` সার্ভিস: `get(key, context)`, context = (connection/customer/package/reseller/zone/branch)। Business Service সরাসরি `setting_values` পড়বে না।
- Type-safe wrapper: প্রতি গ্রুপের জন্য DTO (`BillingPolicy`, `SuspensionPolicy`, `PaymentPolicy`) যাতে কোডে স্ট্রিং key ছড়িয়ে না থাকে।
- সব নীতি-ভিত্তিক সিদ্ধান্ত (suspend হবে কি না, কোন ইনভয়েসে allocation) একটি **Policy ক্লাসে**, যা পুরোপুরি unit-test যোগ্য।
- টেস্ট: প্রতি setting-এর প্রতিটি মানের জন্য অন্তত একটি টেস্ট (বিশেষত বিলিং ও suspension ম্যাট্রিক্স)।
- Seed: নতুন tenant তৈরির সময় প্রিসেট অনুযায়ী `setting_values`।

## ৬. পরবর্তী ডিজাইন-পরামর্শ
এই ক্যাটালগ Billing engine ডিজাইনের ইনপুট। সেখানে `billing.*`, `payment.*`, `suspend.*`, `reseller.*` গ্রুপের প্রতিটি সংমিশ্রণ state diagram ও উদাহরণ গণনা সহ বর্ণিত হবে।
