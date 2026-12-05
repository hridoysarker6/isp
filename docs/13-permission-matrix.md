# Permission Matrix ডিজাইন

সম্পর্কিত: [05-ui-design.md](05-ui-design.md) (ইউজার ধরন), [08-db-schema.md](08-db-schema.md) (`roles`, `permissions`, `user_scopes`), [09-configuration.md](09-configuration.md), [12-suspension-state-machine.md](12-suspension-state-machine.md)
> নিচের রোল, সীমা ও টাকার অঙ্ক **প্রস্তাবিত ডিফল্ট টেমপ্লেট**। প্রতিটি ISP নিজের কাজের ধরন অনুযায়ী রোল বদলাতে/নতুন বানাতে পারবে। ডিজাইনের নিয়ম (§২) বদলায় না।

## ১. নীতি
1. **Deny by default:** স্পষ্ট অনুমতি ছাড়া কিছু নয়।
2. **Least privilege:** যার যতটুকু কাজ, ততটুকু।
3. **চার স্তরের পরীক্ষা:** ফিচার চালু? → permission আছে? → ওই রেকর্ডে স্কোপ আছে? → সীমা/অনুমোদন ঠিক আছে? (+ প্রয়োজনে step-up)।
4. **টাকা ও লাইন-কাটা সবচেয়ে সংবেদনশীল:** এগুলোয় সীমা, maker-checker ও audit।
5. **Secret লেখা-শুধু (write-only):** রাউটার credential কেউ দেখতে পায় না, শুধু বদলাতে পারে।
6. **দায়িত্ব বিভাজন (SoD):** যে টাকা নেয়, সে নিজের সেটেলমেন্ট অনুমোদন করে না।
7. **সবকিছু audit:** কে, কখন, কী, কেন, কোথা থেকে।
8. **Owner-ও সর্বশক্তিমান নয়:** step-up, দ্বৈত-অনুমোদন ও লক-করা নিয়ম owner-কেও মানতে হয়।

## ২. মডেল
### ২.১ উপাদান
| উপাদান | বিবরণ |
|---|---|
| **Permission** | `module.action` (যেমন `payments.reverse`) |
| **Role** | permission-এর সেট (সিস্টেম টেমপ্লেট বা কাস্টম) |
| **Scope** | কোন ডেটার ওপর: `all`, `branch`, `zone`, `pop`, `reseller` (সাব-ট্রি), `own` (নিজের তৈরি), `assigned` (অ্যাসাইনড) |
| **Limit** | রোল-স্তরের সংখ্যাগত সীমা (ছাড় %, refund ৳, promise দিন…) |
| **Approval** | সীমার বাইরে বা ঝুঁকিপূর্ণ কাজে দ্বিতীয় ব্যক্তির অনুমোদন |
| **Step-up** | সংবেদনশীল কাজের আগে পাসওয়ার্ড/2FA পুনঃযাচাই (৫ মিনিটের জানালা) |
| **Field rule** | ক্ষেত্র-স্তরের গোপনীয়তা (ফোন মাস্ক, NID, পাসওয়ার্ড) |
একজন ইউজারের একাধিক রোল ও একাধিক স্কোপ হতে পারে (যেমন "Support, মিরপুর জোন" + "Collector, কাফরুল")। অনুমতি = রোলগুলোর **সংযোগ**, স্কোপ প্রতি (রোল, স্কোপ) জোড়ে আলাদা।

### ২.২ মূল্যায়নের ক্রম
```
অনুরোধ
  1. প্রমাণীকৃত? tenant সক্রিয়? (SaaS read-only হলে write permission বন্ধ, শুধু saas.readonly.allowed_actions
     এবং **টাকা-প্রবেশের পথ সবসময় খোলা**: payments.receive.*, unmatched.match, claims.review, recharge.apply,
     reactivation/force_sync; 09 ডক §৩ নিয়ম ৯)
  2. ফিচার চালু? (প্ল্যান/feature flag: যেমন OLT, reseller মডিউল)
  3. Permission আছে? (deny by default)
  4. Scope: রেকর্ডটি ইউজারের স্কোপে? (অবজেক্ট-স্তর, কেবল রুট-স্তর নয়)
  5. Limit: সংখ্যা সীমার ভেতরে? বাইরে হলে -> অনুমোদন-অনুরোধ
  6. Step-up দরকার? পুনঃযাচাই
  7. অ্যাকশন চালাও + audit (সফল/ব্যর্থ উভয়)
```
- **তালিকা/সার্চ/রিপোর্ট/এক্সপোর্ট:** global query scope দিয়ে স্কোপের বাইরের সারি তৈরিই হয় না (শুধু route policy-র ওপর ভরসা নয়)।
- **IDOR প্রতিরোধ:** ID দিয়ে সরাসরি রেকর্ড চাইলে স্কোপ যাচাই (এবং অন্য tenant-এর ID-তে 404, 403 নয়)।

### ২.৩ চিহ্ন
● পূর্ণ (স্কোপের ভেতরে) · ◐ সীমিত (শর্ত/লিমিট/অনুমোদন; ডানের নোট) · ○ শুধু দেখা · — নেই

## ৩. ISP স্টাফ রোল (টেমপ্লেট)
| কোড | রোল | সাধারণ ব্যবহারকারী |
|---|---|---|
| **OW** | Owner | ISP মালিক |
| **MG** | Manager | ব্যবস্থাপক/শাখা-ব্যবস্থাপক (স্কোপ branch) |
| **AC** | Accountant | হিসাবরক্ষক |
| **SP** | Support | কল সেন্টার/কাস্টমার সাপোর্ট |
| **OP** | Entry Operator | ডেটা এন্ট্রি (বাজারে প্রচলিত নাম) |
| **CL** | Collector | মাঠ-কালেক্টর (মোবাইল) |
| **TC** | Technician | ইনস্টলেশন/মেরামত (মোবাইল) |
| **NW** | Network Engineer | NOC/নেটওয়ার্ক |
| **AU** | Auditor | কেবল-পঠন, সব দেখা |

## ৪. ISP Admin Panel: ম্যাট্রিক্স
স্তম্ভ: OW MG AC SP OP CL TC NW AU

### ৪.১ কাস্টমার
| Permission | OW | MG | AC | SP | OP | CL | TC | NW | AU | নোট |
|---|---|---|---|---|---|---|---|---|---|---|
| `customers.view` | ● | ● | ○ | ● | ● | ◐ | ◐ | ○ | ○ | CL/TC: শুধু অ্যাসাইনড |
| `customers.create` | ● | ● | — | ◐ | ● | — | ◐ | — | — | SP: অনুমোদন-সাপেক্ষ (`customer.activation.requires_approval`); TC: ইনস্টলেশন খসড়া |
| `customers.edit` | ● | ● | — | ● | ◐ | — | — | — | — | OP: নিজের তৈরি, ২৪ ঘণ্টার মধ্যে। ট্যাগ এডিট সম্ভব, কিন্তু ট্যাগ suspension/বিলিং নিয়মে প্রভাব ফেলে না (ছাড় শুধু `service.exempt`) |
| `customers.kyc.view` | ● | ● | — | ◐ | ◐ | — | — | — | ○ | SP: মাস্ক, কারণ দিয়ে reveal; OP: শুধু আপলোড |
| `customers.kyc.approve` | ● | ● | — | — | — | — | — | — | — | |
| `customers.transfer` (এলাকা/রিসেলার বদল) | ● | ◐ | — | — | — | — | — | — | — | MG: অনুমোদন |
| `customers.archive` | ● | ◐ | — | — | — | — | — | — | — | MG: অনুমোদন |
| `customers.export` | ● | ◐ | ● | — | — | — | — | — | ◐ | step-up, স্কোপ-সীমিত, audit |
| `customers.import` | ● | ◐ | — | — | — | — | — | — | — | dry-run আগে; MG: অনুমোদন |
| `customers.secret.reveal` | ◐ | ◐ | — | ◐ | — | — | ◐ | ● | — | **ডিফল্ট বন্ধ**; চালু হলে step-up + কারণ + audit |
| `customers.secret.reset` | ● | ● | — | ● | — | — | ● | ● | — | নতুন পাসওয়ার্ড কাস্টমারকে SMS |

### ৪.২ সংযোগ ও সার্ভিস নিয়ন্ত্রণ
| Permission | OW | MG | AC | SP | OP | CL | TC | NW | AU | নোট |
|---|---|---|---|---|---|---|---|---|---|---|
| `connections.create` | ● | ● | — | ◐ | ● | — | ◐ | ● | — | TC: অ্যাসাইনড টাস্কে |
| `connections.change_package` | ● | ● | — | ◐ | — | — | — | ◐ | — | SP: `package_change.*` নিয়ম ও ফি সীমা; NW: প্রযুক্তিগত সংশোধন |
| `connections.change_network` (router/IP/MAC) | ● | ◐ | — | — | — | — | ◐ | ● | — | MG: অনুমোদন; TC: অ্যাসাইনড টাস্ক |
| `service.hold.manual` (ব্লক) | ● | ● | — | ◐ | — | — | — | ◐ | — | SP: শুধু restricted ও মেয়াদসহ; NW: প্রযুক্তিগত/অপব্যবহার |
| `service.hold.abuse_legal` | ● | ◐ | — | — | — | — | — | ◐ | — | **দ্বৈত অনুমোদন** (owner + একজন) |
| `service.unblock` | ● | ● | — | ◐ | — | — | — | ◐ | — | নিজে যে hold বসায়নি তা সরাতে অনুমোদন |
| `service.promise` | ● | ● | ◐ | ◐ | — | ◐ | — | — | — | `promise.max_*` ও রোল লিমিট; CL: অনুরোধ জমা |
| `service.exempt` (suspension-ছাড়) | ● | ◐ | — | — | — | — | — | — | — | কারণ ও মেয়াদ বাধ্যতামূলক; MG: অনুমোদন; মাসিক exempt রিপোর্ট owner-কে |
| `service.pause` | ● | ● | — | ◐ | — | — | — | — | — | `pause.max_days`; SP: ফি মওকুফ নয় |
| `service.force_sync` | ● | ● | — | ◐ | — | — | — | ● | — | SP: নিজের কাস্টমারে |
| `service.terminate` | ● | ◐ | — | — | — | — | — | — | — | MG: অনুমোদন; কখনো SP/OP নয় |
| `service.reinstate` | ● | ◐ | — | — | — | — | — | — | — | `terminate.reinstate_days`-এর মধ্যে |
| `suspension.run.approve` (held ব্যাচ) | ● | ◐ | — | — | — | — | — | — | — | MG: ছোট ব্যাচ; বড়/সব ব্যাচে OW |

### ৪.৩ বিলিং ও পেমেন্ট
| Permission | OW | MG | AC | SP | OP | CL | TC | NW | AU | নোট |
|---|---|---|---|---|---|---|---|---|---|---|
| `invoices.view` | ● | ● | ● | ◐ | ○ | ◐ | — | — | ○ | SP: কাস্টমার-স্তর; CL: অ্যাসাইনড বকেয়া |
| `invoices.adjust` (credit/debit note) | ● | ◐ | ● | — | — | — | — | — | — | MG: লিমিট |
| `invoices.void` | ● | ◐ | ◐ | — | — | — | — | — | — | AC/MG: অনুমোদন-সাপেক্ষ; পরিশোধিত হলে আগে reversal |
| `discounts.apply` | ● | ◐ | ◐ | ◐ | — | ◐ | — | — | — | রোল লিমিট; CL: `collector.can_give_discount` |
| `discounts.approve` | ● | ◐ | — | — | — | — | — | — | — | MG: নিজের লিমিটের ওপরে OW |
| `latefee.waive` | ● | ● | ◐ | ◐ | — | — | — | — | — | লিমিট |
| `writeoff.propose` / `writeoff.approve` | ●/● | ◐/— | ●/— | — | — | — | — | — | — | AC প্রস্তাব, OW অনুমোদন |
| `recharge.apply` | ● | ● | ● | ● | ● | ◐ | — | — | — | CL: নিজের নগদ আদায়ে |
| `payments.receive.cash` | ● | ● | ● | ● | ● | ● | — | — | — | কাউন্টারে খোলা teller session লাগে (`teller.session.required`); CL: নিজের collector_cash |
| `teller.session.open/close` | ● | ● | ● | ● | ● | — | — | — | — | নিজের ড্রয়ার; বন্ধে settlement জমা |
| `payments.receive.digital_manual` (TrxID) | ● | ● | ● | ● | ◐ | ◐ | — | — | — | `payment.manual.trx_verification` অনুযায়ী flag/hold |
| `payments.view` | ● | ● | ● | ◐ | ◐ | ◐ | — | — | ○ | SP: কাস্টমার-স্তর; OP/CL: নিজের এন্ট্রি |
| `payments.reverse` | ● | ◐ | ◐ | — | — | — | — | — | — | `edit_window` মধ্যে নিজে; বাইরে অনুমোদন |
| `payments.refund` | ● | ◐ | ◐ | — | — | — | — | — | — | লিমিট; step-up |
| `payments.backdate` | ● | — | ◐ | — | — | — | — | — | — | `payment.backdate.allowed_days` |
| `unmatched.view` / `unmatched.match` | ●/● | ●/● | ●/● | ●/● | ◐/◐ | —/— | —/— | —/— | ○/— | OP: ৯৫%-এর উপরের সাজেশনে |
| `unmatched.unmatch` | ● | ◐ | ● | — | — | — | — | — | — | audit |
| `claims.review` | ● | ● | ● | ● | — | — | — | — | — | |
| `reconcile.import_statement` | ● | ◐ | ● | — | — | — | — | — | — | |
| `settlements.submit` (collector/teller) | ● | ● | ● | ● | ● | ● | — | — | — | নিজেরটা (collector বা কাউন্টার ক্যাশ সেশন) |
| `settlements.approve` | ● | ◐ | ● | — | — | — | — | — | — | **নিজের সেটেলমেন্ট নয়** |
| `unmatched.conflict.resolve` (TrxID বিরোধ) | ● | ◐ | ● | — | — | — | — | — | — | যে স্টাফ ম্যানুয়াল এন্ট্রি দিয়েছে সে নিজে সমাধান করে না |
| `wallet.adjust` (কাস্টমার) | ● | — | ◐ | — | — | — | — | — | — | লিমিট + অনুমোদন |
| `payments.tax_deduction.record` / `.verify` (AIT/VDS) | ●/● | ◐/— | ●/● | —/— | —/— | —/— | —/— | —/— | ○/— | নগদ ছাড়াই AR কমায়; সার্টিফিকেট নম্বর বাধ্যতামূলক বা `awaiting_certificate`; যে রেকর্ড করেছে সে নিজে verify করে না |
| `gateways.configure` | ● | — | — | — | — | — | — | — | — | step-up; secret write-only |
| `sms_forwarder.manage` | ● | ◐ | — | — | — | — | — | — | — | |

### ৪.৪ রিসেলার (ISP-র দিক থেকে)
| Permission | OW | MG | AC | SP | OP | CL | TC | NW | AU | নোট |
|---|---|---|---|---|---|---|---|---|---|---|
| `resellers.view` | ● | ● | ● | ○ | — | — | — | — | ○ | |
| `resellers.manage` (তৈরি, রেট, limit) | ● | ◐ | — | — | — | — | — | — | — | MG: অনুমোদন |
| `resellers.wallet.topup_approve` | ● | ◐ | ● | — | — | — | — | — | — | |
| `resellers.wallet.adjust` | ● | — | ◐ | — | — | — | — | — | — | অনুমোদন |
| `resellers.commission.pay` | ● | — | ● | — | — | — | — | — | — | |

### ৪.৫ নেটওয়ার্ক
| Permission | OW | MG | AC | SP | OP | CL | TC | NW | AU | নোট |
|---|---|---|---|---|---|---|---|---|---|---|
| `routers.view` | ● | ● | — | ○ | — | — | ○ | ● | ○ | credential কখনো দৃশ্যমান নয় |
| `routers.manage` | ● | — | — | — | — | — | — | ● | — | |
| `routers.credentials.rotate` | ● | — | — | — | — | — | — | ● | — | step-up |
| `olt.view` (ONU/সিগন্যাল) | ● | ● | — | ● | — | — | ● | ● | ○ | |
| `olt.manage` | ● | — | — | — | — | — | — | ● | — | |
| `commands.view` | ● | ● | — | ◐ | — | — | — | ● | ○ | SP: নিজের কাস্টমার |
| `commands.retry` / `commands.cancel` | ●/● | ◐/— | —/— | ◐/— | —/— | —/— | —/— | ●/● | —/— | SP: শুধু reactivation retry |
| `network.settings` (walled garden, reconcile নীতি) | ● | — | — | — | — | — | — | ◐ | — | step-up; প্রিভিউ। NW: walled garden হ্যাঁ, কিন্তু `on_external_change`/`report_to` বদল শুধু OW (যে রাউটারে হাত দিতে পারে সে নিজের নজরদারি বন্ধ করতে পারে না) |
| `network.external_changes.view` | ● | ◐ | — | — | — | — | — | ○ | ● | বাহ্যিক পরিবর্তন ও অচেনা secret রিপোর্ট |
| `compliance.ip_lookup` / `.export` | ●/● | —/— | —/— | —/— | —/— | —/— | —/— | ◐/— | ○/○ | "এই সময়ে এই IP (+port) কার"; step-up + কারণ বাধ্যতামূলক, প্রতিটি অনুসন্ধান `compliance_lookups`-এ; NW: OW-এর দেওয়া সাময়িক অনুমতিতে। AU শুধু লগ দেখে |
| `network.diagram.edit` | ● | ◐ | — | — | — | — | ◐ | ● | — | TC: নিজের এলাকা |
| `migration.run` | ● | — | — | — | — | — | — | ◐ | — | আলাদা Migration অনুমতি; cutover-এ OW অনুমোদন |

### ৪.৬ সাপোর্ট, টাস্ক, ইনভেন্টরি
| Permission | OW | MG | AC | SP | OP | CL | TC | NW | AU | নোট |
|---|---|---|---|---|---|---|---|---|---|---|
| `tickets.view` | ● | ● | ○ | ● | ◐ | — | ◐ | ◐ | ○ | OP: নিজের খোলা; TC: অ্যাসাইনড |
| `tickets.create` | ● | ● | — | ● | ● | ◐ | ◐ | ● | — | |
| `tickets.assign` / `tickets.close` | ●/● | ●/● | —/— | ●/● | —/— | —/— | —/◐ | ◐/◐ | —/— | TC: নিজেরটা resolve |
| `tasks.execute` | — | — | — | — | — | ◐ | ● | ◐ | — | নিজের অ্যাসাইনড |
| `tasks.assign` | ● | ● | — | ◐ | — | — | — | ◐ | — | |
| `outage.declare` | ● | ● | — | ◐ | — | — | — | ● | — | বাল্ক SMS আলাদা অনুমতি |
| `inventory.view` | ● | ● | ○ | — | — | — | ◐ | ○ | ○ | TC: নিজের স্টক |
| `inventory.move` | ● | ● | — | — | — | — | ◐ | — | — | TC: গ্রহণ/ফেরত |
| `inventory.adjust` | ● | ◐ | ◐ | — | — | — | — | — | — | অনুমোদন |
| `assets.assign` (ডিভাইস কাস্টমারকে) | ● | ● | — | — | ◐ | — | ● | ◐ | — | |

### ৪.৭ অ্যাকাউন্টিং, HR, রিপোর্ট
| Permission | OW | MG | AC | SP | OP | CL | TC | NW | AU | নোট |
|---|---|---|---|---|---|---|---|---|---|---|
| `expenses.create` | ● | ◐ | ● | — | — | — | — | — | — | |
| `expenses.approve` | ● | ◐ | ◐ | — | — | — | — | — | — | রোল লিমিট |
| `reports.financial` (আয়-ব্যয়, Balance Sheet) | ● | ◐ | ● | — | — | — | — | — | ○ | MG: নিজ শাখা |
| `reports.operational` | ● | ● | ◐ | ◐ | — | — | — | ◐ | ○ | |
| `accounting.period_lock` | ● | — | ◐ | — | — | — | — | — | — | AC প্রস্তাব, OW চূড়ান্ত |
| `hr.employees.manage` | ● | ◐ | ◐ | — | — | — | — | — | — | |
| `hr.salary.view/process` | ● | — | ◐ | — | — | — | — | — | ○ | AC: প্রক্রিয়া, অনুমোদন OW |
| `targets.set` | ● | ● | — | — | — | — | — | — | — | দেখা: সবাই নিজের টার্গেট |

### ৪.৮ বার্তা ও SMS
| Permission | OW | MG | AC | SP | OP | CL | TC | NW | AU | নোট |
|---|---|---|---|---|---|---|---|---|---|---|
| `sms.send_single` | ● | ● | ◐ | ● | ● | ◐ | — | — | — | AC: বকেয়া ফলো-আপ টেমপ্লেটে; CL: নির্দিষ্ট টেমপ্লেট |
| `sms.send_bulk` | ● | ● | ◐ | — | — | — | — | ◐ | — | সংখ্যা সীমা + অনুমোদন; NW: outage বার্তা |
| `sms.templates.edit` | ● | ◐ | — | — | — | — | — | — | — | |
| `sms.gateway.manage` / `sms.credit.topup` | ●/● | —/— | —/— | —/— | —/— | —/— | —/— | —/— | —/— | শুধু OW; secret write-only |
| `sms.logs.view` | ● | ● | ◐ | ◐ | — | — | — | — | ○ | |

### ৪.৯ সেটিংস ও প্রশাসন
| Permission | OW | MG | AC | SP | OP | CL | TC | NW | AU | নোট |
|---|---|---|---|---|---|---|---|---|---|---|
| `settings.billing` | ● | ○ | ◐ | — | — | — | — | — | ○ | AC: VAT/নম্বর ফরম্যাট; প্রিভিউ + effective-date |
| `settings.suspension` | ● | ◐ | — | — | — | — | — | — | ○ | step-up + impact preview |
| `settings.payments` | ● | — | ◐ | — | — | — | — | — | ○ | |
| `settings.reseller` | ● | ◐ | — | — | — | — | — | — | ○ | |
| `settings.ui_branding` | ● | ◐ | — | — | — | — | — | — | — | |
| `settings.security` (2FA, IP allowlist) | ● | — | — | — | — | — | — | — | ○ | step-up |
| `users.manage` | ● | ◐ | — | — | — | — | — | — | — | MG: নিজের চেয়ে নিচের রোল, নিজের শাখায় |
| `roles.manage` | ● | — | — | — | — | — | — | — | — | |
| `audit.view` | ● | ◐ | — | — | — | — | — | — | ● | MG: নিজ স্কোপ |
| `audit.export` | ● | — | — | — | — | — | — | — | ◐ | step-up |
| `data.backup_export` (পূর্ণ) | ● | — | — | — | — | — | — | — | — | step-up + owner-কে বিজ্ঞপ্তি |
| `saas.billing.view` ("My Bill") | ● | ○ | ○ | — | — | — | — | — | — | |

## ৫. প্রস্তাবিত রোল লিমিট (উদাহরণ ডিফল্ট)
| লিমিট কী | MG | AC | SP | OP | CL | নোট |
|---|---|---|---|---|---|---|
| ছাড়/ইনভয়েস | ১০% | ৫% | ০ (অনুরোধ) | ০ | `collector.can_give_discount` | সীমার ওপরে OW অনুমোদন |
| promise (দিন) | ৭ | ৩ | ৩ | — | অনুরোধ | `promise.max_days` |
| refund (৳) | ১,০০০ | ২,০০০ | ০ | ০ | ০ | অতিরিক্তে OW |
| late fee waive | সব | ৩০০ | ১০০ | — | — | |
| backdate (দিন) | — | ২ | — | — | — | `payment.backdate.allowed_days` |
| বাল্ক SMS (জন) | ৫০০ | ১০০ | — | — | — | `security.bulk_action.confirm_threshold` |
| expense অনুমোদন (৳) | ১০,০০০ | ৫,০০০ | — | — | — | |
| collector নগদ হাতে (৳) | — | — | — | — | ২৫,০০০ | সীমা ছুঁলে settlement বাধ্যতামূলক (`collector.cash_limit_minor`); ledger-এর `collector_cash` money account থেকে গণনা |
| suspend ব্যাচ অনুমোদন | ছোট (≤ ২%) | — | — | — | — | বড়তে OW |
সংরক্ষণ: `role_limits(role_id, key, value)`। সীমার ভেতরে নিজেই; বাইরে → `approval_requests`।

## ৬. Maker-Checker (অনুমোদন প্রবাহ)
```
Maker অ্যাকশন চায় (সীমার বাইরে/অনুমোদনযোগ্য)
  -> approval_requests (action_type, payload, amount, requester, expires_at)
  -> যোগ্য approver-এ নোটিফিকেশন (রোল + স্কোপ + উচ্চতর লিমিট)
  -> approve/reject (কারণ)
  -> অনুমোদিত হলে একই Service চলে (approved_request_id সহ), idempotent
```
নিয়ম:
- **requester ≠ approver।** (মালিক নিজেই requester হলেও দ্বিতীয় অনুমোদন দরকার শুধু `abuse_legal`, বড় write-off ও migration cutover-এ।)
- **এক-ব্যক্তি ISP (সরল মোড):** যোগ্য দ্বিতীয় approver না থাকলে owner নিজে অনুমোদন করতে পারে (`security.approval.sole_owner_self_approve`, ডিফল্ট true): step-up + কারণ বাধ্যতামূলক, audit-এ "self-approved", সাপ্তাহিক সারাংশ owner-এর ইমেইল/SMS-এ। নইলে refund বা held suspension ব্যাচ চিরকাল আটকে থাকত। দ্বিতীয় যোগ্য ইউজার যোগ হলেই এই ছাড় নিজে বন্ধ।
- অনুরোধের মেয়াদ (`security.approval.expiry_hours`, ডিফল্ট ২৪)। মেয়াদ গেলে বাতিল।
- অনুমোদন-সময়ে payload অপরিবর্তনীয় (hash); পরিবর্তন মানে নতুন অনুরোধ।
- অনুমোদনযোগ্য কাজ: ছাড় সীমার ওপরে, refund, reversal (window-এর বাইরে), write-off, wallet adjust, backdate, ব্যাচ suspend, `abuse_legal`, terminate, customer archive/import, cutover, রিসেলার রেট/লিমিট বদল।

## ৭. Step-up ও গোপন তথ্য
**Step-up (পাসওয়ার্ড/2FA পুনঃযাচাই):** পূর্ণ এক্সপোর্ট, refund, reversal, gateway/SMS credential বদল, router credential rotate, secret reveal (চালু থাকলে), `settings.security/suspension`, রোল/ইউজার বদল, ডেটা ব্যাকআপ।
**ক্ষেত্র-স্তরের নিয়ম:**
| ক্ষেত্র | আচরণ |
|---|---|
| ফোন | `ui.mask_phone_for_roles` অনুযায়ী মাস্ক (`01711-••••45`); collector নিজের অ্যাসাইনডে পূর্ণ; কল-বোতামে সরাসরি ডায়াল (সংখ্যা না দেখিয়ে সম্ভব হলে) |
| NID/KYC ছবি | সংরক্ষিত এনক্রিপ্টেড; দেখা কারণসহ; `data_access_logs`-এ লগ |
| PPPoE পাসওয়ার্ড | ডিফল্ট দৃশ্যমান নয়; reset দিয়ে নতুন (SMS); দেখাতে হলে নীতি চালু + step-up |
| Router/gateway/SMS secret | **write-only**; শুধু "সংযোগ পরীক্ষা" ও rotate |
| আর্থিক ক্ষেত্র | যে রোলে `reports/payments.view` নেই, তার কাছে ইনভয়েসের মোট/লাভ-ক্ষতি অনুপস্থিত |
| রিসেলার wholesale/margin | শুধু ISP স্তরে (OW/AC/MG); রিসেলার নিজের রেট দেখে, উপরের স্তরের margin নয় |

## ৮. দায়িত্ব বিভাজন (Segregation of Duties)
| বিরোধ | প্রয়োগ |
|---|---|
| একই ব্যক্তি payment reverse/refund করে ও অনুমোদন দেয় | requester ≠ approver |
| collector বা কাউন্টার-স্টাফ নিজের settlement অনুমোদন করে | `settlements.approve` নিজের জন্য নিষিদ্ধ |
| স্টাফ রাউটারে হাতে লাইন চালু করে নগদ রাখে | reconcile `revert` + বাহ্যিক-পরিবর্তন রিপোর্ট সরাসরি owner-কে (12 ডক §৫.৫) |
| সাপোর্ট পরিচিতকে suspend-মুক্ত রাখে | ছাড় শুধু `service.exempt` (মেয়াদ, অনুমোদন, রিপোর্ট), ট্যাগে নয় |
| `users.manage` ও আর্থিক অনুমতি একসাথে বেশি | রোল সংমিশ্রণ সতর্কতা (অ্যাডমিন UI) |
| payment এন্ট্রিকারী নিজেই পরে তা সংশোধন (window-এর পর) | অনুমোদন লাগে |
| network engineer নিজের কাস্টমারের বিল পরিবর্তন | বিলিং অনুমতি আলাদা, NW-র নেই |
| ইউজার নিজের রোল/লিমিট বাড়ায় | নিজেকে নিজে গ্রান্ট নিষিদ্ধ, নিজের স্তরের ওপরের রোল দেওয়া নিষিদ্ধ |
**অন্তত একজন Owner** সবসময়; শেষ Owner মোছা/ডাউনগ্রেড নিষিদ্ধ; ownership transfer ধাপে (২FA + নতুন owner-এর নিশ্চিতকরণ)।

## ৯. রিসেলার পোর্টাল
কেবল নিজের সাব-ট্রি (`user_scopes: reseller`)। ISP কোন ক্ষমতা দেবে তা `reseller.can_*` সেটিংস (09 ডক) দিয়ে নিয়ন্ত্রিত; ম্যাট্রিক্স তার সর্বোচ্চ সীমা।
স্তম্ভ: RO (Reseller Owner), RS (Reseller Staff), SR (Sub-reseller Owner)
| Permission | RO | RS | SR | নোট |
|---|---|---|---|---|
| `r.customers.view` | ● | ● | ● | নিজের সাব-ট্রি |
| `r.customers.create` | ◐ | ◐ | ◐ | `reseller.can_create_customer` |
| `r.customers.edit` | ● | ◐ | ● | RS: সীমিত ক্ষেত্র |
| `r.connections.change_package` | ◐ | — | ◐ | ISP-অনুমোদিত প্যাকেজ তালিকা |
| `r.recharge.apply` | ● | ● | ● | wallet থেকে wholesale; ব্যালান্স/limit যাচাই |
| `r.service.suspend/unsuspend` | ◐ | — | ◐ | `reseller.can_suspend`; ISP-র hold-এর ওপর নয় |
| `r.payments.record_cash` | ● | ● | ● | নিজের কালেকশন |
| `r.invoices.view` | ● | ◐ | ● | |
| `r.wallet.view` / `r.wallet.topup` | ●/● | ○/— | ●/● | topup অনুমোদন ISP-র |
| `r.commission.view` | ● | — | ● | |
| `r.pricing.set` | ◐ | — | ◐ | `reseller.can_set_price`, min/max |
| `r.subreseller.manage` | ◐ | — | — | `reseller.sub_reseller.enabled` ও max_depth |
| `r.reports.view` | ● | ◐ | ● | শুধু নিজের |
| `r.branding.edit` | ◐ | — | ◐ | `reseller.branding.enabled` |
| `r.sms.send` | ◐ | ◐ | ◐ | নিজের কাস্টমারে, সংখ্যা সীমা |
| ISP-র রাউটার/OLT/ledger/সেটিংস/অন্য রিসেলার/wholesale-এর উপরের margin | — | — | — | **কখনো নয়** |

## ১০. কাস্টমার পোর্টাল (শুধু নিজের)
| ক্ষমতা | ডিফল্ট |
|---|---|
| প্রোফাইল দেখা; ঠিকানা/ইমেইল বদল | ✓ |
| ফোন নম্বর বদল | OTP পুরোনো ও নতুন নম্বরে |
| ইনভয়েস/রসিদ/মেয়াদ দেখা ও ডাউনলোড | ✓ |
| অনলাইন পেমেন্ট ও "আমি পেমেন্ট করেছি" | ✓ |
| প্যাকেজ বদল (এখনই/পরের সাইকেল) | `package_change.by_customer` |
| ব্যবহার (usage) গ্রাফ | `usage.collection_level` ≠ `sessions_only` হলে |
| টিকিট খোলা/দেখা | ✓ |
| PPPoE পাসওয়ার্ড দেখা | `customer.portal.show_pppoe_password` (ডিফল্ট বন্ধ; চালু হলে OTP step-up); বদলানো সম্ভব |
| রেফারেল | `customer.referral.enabled` |
| অন্য কাস্টমার/ধারাবাহিক ID অনুমান (enumeration) | **প্রতিরোধ:** uuid, OTP, rate limit |
লগইন: OTP (ডিফল্ট) বা পাসওয়ার্ড; ব্যর্থ চেষ্টায় লক ও SMS সতর্কতা।

## ১১. Platform (Central) ম্যাট্রিক্স
স্তম্ভ: PO (Platform Owner), PS (Platform Support), PB (Platform Billing), PD (DevOps)
| Permission | PO | PS | PB | PD | নোট |
|---|---|---|---|---|---|
| tenants.view (মেটা) | ● | ● | ● | ● | ব্যবসায়িক ডেটা নয় |
| tenants.create/suspend/terminate | ● | — | ◐ | — | PB: subscription-সংক্রান্ত |
| saas.plans/subscriptions.manage | ● | — | ● | — | |
| saas.invoices/payments | ● | — | ● | — | |
| sms.credit.manage | ● | — | ● | — | |
| feature_flags.manage | ● | — | — | ◐ | |
| **impersonation** (tenant ডেটা দেখা) | ● | ◐ | — | — | নিচের শর্ত |
| tenant DB সরাসরি অ্যাক্সেস | ◐ | — | — | ◐ | break-glass, দ্বৈত অনুমোদন, সময়-সীমিত, সম্পূর্ণ লগ |
| gateway_webhook_inbox / sms_parser_rules | ● | ◐ | — | ● | |
| platform audit | ● | ○ | ○ | ○ | |
**Impersonation নিয়ম:**
1. tenant owner-এর সম্মতি বা সক্রিয় সাপোর্ট টিকিট বাধ্যতামূলক।
2. ডিফল্ট **read-only**; লেখা আলাদা, স্পষ্ট কারণ ও অনুমতি।
3. সময়সীমা (যেমন ৩০ মিনিট), স্ক্রিনে ব্যানার।
4. secret, পাসওয়ার্ড, NID ছবি কখনো দেখা যায় না।
5. **tenant-এর audit লগে দৃশ্যমান** ("Platform support ... সময়ে প্রবেশ করেছিল, কারণ ...")।
6. সব ঘটনা `impersonation_logs` ও central audit-এ।
> আপনার (প্ল্যাটফর্ম মালিকের) কাছে সব ISP-র আর্থিক ও কাস্টমার ডেটা আছে। এই কারণে কোম্পানি-স্তরে অ্যাক্সেস নীতি, কর্মী পরিবর্তনের সময় অ্যাক্সেস বাতিল, আর কাস্টমার ডেটা সুরক্ষা আইন/নীতির বাধ্যবাধকতা যাচাই জরুরি।

## ১২. মোবাইল অ্যাপ (Collector, Technician)
- আলাদা token ability (`collector:*`, `technician:*`); web admin-এর token নয়।
- **ডিভাইস বাঁধা:** `user_devices`; নতুন ডিভাইসে অ্যাডমিন অনুমোদন; দূর থেকে revoke/wipe।
- অফলাইন ক্যাশে শুধু অ্যাসাইনড ডেটা, এনক্রিপ্টেড লোকাল স্টোরেজ, মেয়াদ (`collector.offline.max_hours`)।
- অ্যাপ লক (পিন/বায়োমেট্রিক), ইনঅ্যাকটিভিটি টাইমআউট।
- স্কোপ পরিবর্তন (রুট বদল) সার্ভারে সিদ্ধান্ত; ক্যাশ পরের sync-এ মুছে যায়।
- নগদ সীমা ছুঁলে নতুন আদায় আটকায় যতক্ষণ না settlement।

## ১৩. কাস্টম রোল ও জীবনচক্র
- **সিস্টেম রোল** (OW, MG, …) টেমপ্লেট, মুছা যায় না; **ক্লোন** করে কাস্টম রোল তৈরি।
- নতুন রিলিজে নতুন permission স্বয়ংক্রিয় **কোনো কাস্টম রোলে যোগ হয় না** (deny by default); অ্যাডমিন UI-তে "নতুন permission" তালিকা।
- ব্যবহারকারীর **নিষ্ক্রিয়তা:** `security.dormant_disable_days` (ডিফল্ট ৯০) পরে স্বয়ংক্রিয় নিষ্ক্রিয়।
- **কর্মী ছাড়লে:** এক ক্লিকে সব সেশন/ডিভাইস/token বাতিল।
- **Access review রিপোর্ট:** "কার কী অনুমতি, শেষ কবে ব্যবহার, উচ্চ-ঝুঁকির সংমিশ্রণ", ত্রৈমাসিক পর্যালোচনা প্রস্তাবিত।
- রোল/লিমিট বদল সবসময় audit-এ ও (Owner-কে) বিজ্ঞপ্তি।

## ১৪. বাস্তবায়ন নির্দেশ
- Permission কোডের একক উৎস (enum/ডেটা ফাইল) → seeder, UI, টেস্ট একই উৎস থেকে।
- **Laravel Policy + Gate:** প্রতি মডেলে Policy; Controller-এ `authorize()`; Service-এ আবার `ensure()` (queue/API/কনসোল পথেও নিরাপদ)।
- **Global scope** ও `ScopedQuery` রিপোজিটরিতে (তালিকা/রিপোর্ট/এক্সপোর্ট)।
- `PermissionResolver::can(user, permission, ?subject)`: ফিচার → permission → scope → limit; ফল `Allow | Deny | NeedsApproval | NeedsStepUp`।
- ক্যাশ (Redis, user+tenant কী, পরিবর্তনে invalidate)।
- Spatie `laravel-permission` ব্যবহার করা যায়, কিন্তু scope, limit, approval ও step-up কাস্টম স্তরে লাগবেই; তাই বিদ্যমান টেবিল (`roles`, `permissions`, `role_permissions`, `user_roles`, `user_scopes`) নিজেরা রাখার প্রস্তাব (tenant-DB-ভিত্তিক, সহজ)।
- UI: নিষিদ্ধ বোতাম লুকানো (UX), কিন্তু **সার্ভারে সবসময় যাচাই** (UI লুকানো নিরাপত্তা নয়)।
- Denied চেষ্টা লগ (সংখ্যা সীমিত করে; অতিরিক্ত হলে অ্যালার্ট)।

## ১৫. ডেটা মডেল সংযোজন
| টেবিল/কলাম | বিবরণ |
|---|---|
| `permissions` বাড়তি কলাম | `module`, `feature_key` (প্ল্যান/ফ্ল্যাগ), `is_sensitive`, `requires_step_up`, `requires_approval_default` |
| `roles` বাড়তি | `is_system`, `parent_template` |
| `role_limits` | role_id, key, value, unit |
| `user_scopes` (বিদ্যমান) | scope_type (`branch|zone|pop|reseller|own|assigned`), scope_id, role_id (কোন রোলের জন্য) |
| `approval_requests` | uuid, action_type, subject_type/id, payload_hash, payload json, amount_minor, requester_id, approver_id, status (`pending|approved|rejected|expired|executed`), reason, expires_at, executed_at |
| `data_access_logs` | user_id, subject_type/id, field (`kyc|secret|phone`), reason, ip, at |
| `user_devices` | user_id, device_id, label, status, last_seen_at, revoked_at |
| `users` বাড়তি | `status`, `last_active_at`, `must_change_password`, `2fa` |
| `audit_logs` (বিদ্যমান) | + `result` (`allowed|denied`), `approval_id`, `via` (`web|api|app|system`) |

## ১৬. কনফিগারেশন (নতুন, 09 ডকে যোগ হয়েছে)
`security.step_up.window_min`, `security.reveal_secret.enabled`, `security.dormant_disable_days`, `security.approval.expiry_hours`, `security.approval.dual_actions`, `security.approval.sole_owner_self_approve`, `customer.portal.show_pppoe_password`, `security.device_binding.required_roles`, `security.collector.offline_cache`, `teller.session.required`, `network.reconcile.report_to`।
নতুন টেবিল (08 ডক): `suspension_exemptions`, `teller_sessions`, `reconcile_findings`।

## ১৭. টেস্ট
- **ম্যাট্রিক্স-চালিত:** এই ডকের টেবিল থেকে ডেটা ফাইল (CSV/YAML) → প্রতিটি `(রোল × permission)`-এর জন্য প্রত্যাশিত ফল; পরীক্ষা অটো-জেনারেট; ম্যাট্রিক্স বদলালে টেস্টও বদলায় (একক উৎস)।
- **Scope লিক:** শাখা A-র ইউজারের শাখা B-র কাস্টমার তালিকা/সার্চ/রিপোর্ট/এক্সপোর্ট/API-তে অনুপস্থিত।
- **IDOR:** অন্য স্কোপ/tenant-এর ID সরাসরি অনুরোধে ব্যর্থ।
- **Limit ও approval:** সীমার ঠিক ভেতরে/ঠিক বাইরে; requester = approver নিষিদ্ধ; মেয়াদোত্তীর্ণ অনুরোধ; payload বদলে অনুমোদন অকার্যকর।
- **Step-up:** জানালা ভেতরে/বাইরে।
- **SoD:** নিজের settlement অনুমোদন, নিজের রোল বাড়ানো, শেষ owner মোছা।
- **Field rule:** মাস্ক, NID reveal লগ, secret write-only (API রেসপন্সে কখনো আসে না)।
- **ফিচার ফ্ল্যাগ:** বন্ধ মডিউলের এন্ডপয়েন্ট 404/403।
- **SaaS read-only:** লেখা বন্ধ, অনুমোদিত অ্যাকশন চলে, **টাকা-প্রবেশ ও reactivation সবসময় চলে**, end-customer-এ কোনো প্রভাব নেই।
- **Exempt/ট্যাগ:** `customers.edit` দিয়ে ট্যাগ বদলে suspension এড়ানো যায় না; `service.exempt` ছাড়া exemption তৈরি ব্যর্থ।
- **Self-approve:** দ্বিতীয় যোগ্য approver থাকলে owner self-approve অকার্যকর; না থাকলে step-up ও কারণ ছাড়া অকার্যকর।
- **Impersonation:** read-only, সময়সীমা, tenant audit-এ দৃশ্যমান, secret অদৃশ্য।
- **Reseller সাব-ট্রি:** উপরের/পাশের রিসেলার অদৃশ্য; wholesale-এর উপরের margin অদৃশ্য।
- **Mass-assignment/পারমিশন বাইপাস:** ফর্মে অতিরিক্ত ফিল্ড (যেমন `reseller_id`, `status`) পাঠিয়ে বাইপাস চেষ্টা ব্যর্থ।
- **মোবাইল:** revoke-এর পরে token অচল, অফলাইন ক্যাশ মেয়াদ।

## ১৮. খোলা প্রশ্ন
1. এই ৯টি স্টাফ রোল বাস্তবে যথেষ্ট? কোনো রোল (যেমন "Store-keeper", "HR", "Branch Accountant") আলাদা দরকার?
2. PPPoE পাসওয়ার্ড কাস্টমার বা স্টাফ দেখতে পাবে কি, না শুধু reset? (ডিফল্ট: দেখা নয়, reset)
3. ~~ক্ষুদ্র ISP-তে "সরল মোড"~~ → সিদ্ধান্ত: যোগ্য দ্বিতীয় approver না থাকলে owner self-approve (step-up, কারণ, audit, সাপ্তাহিক সারাংশ; §৬)।
4. Collector কি কাস্টমারের সম্পূর্ণ ফোন নম্বর দেখবে?
5. Maker-checker ছোট ISP-র জন্য ডিফল্ট চালু নাকি বন্ধ? (প্রস্তাব: সীমা-ভিত্তিক, ছোট ISP-তে সীমা বেশি রেখে কার্যত বন্ধ)
6. প্ল্যাটফর্ম কর্মী নিয়োগে ব্যাকগ্রাউন্ড/NDA ও tenant-এর সম্মতি নীতি।
