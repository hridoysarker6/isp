# Demo data (local only)

```powershell
php artisan demo:seed
```

চারটা demo ISP আবার নতুন করে বানাতে (তারিখগুলো আজকের হিসাবে হবে):

```powershell
php artisan demo:seed --fresh
```

- শুধু `local` ও `testing` environment-এ চলে।
- **এই মেশিনের সব login-এর পাসওয়ার্ড `password` হয়ে যায়** (platform staff, প্রতিটা ISP-র staff, reseller, collector)। নতুন লাইনের PPPoE পাসওয়ার্ডও `password`।
- `--fresh` শুধু `padma`, `meghna`, `surma`, `teesta` মোছে। `demo`, `netzone` যেমন আছে থাকে।
- গ্রাহকের (subscriber) কোনো login নেই; তারা SMS-এর pay link ব্যবহার করে।

## hosts ফাইল

Windows-এ wildcard নেই, তাই একবার Administrator PowerShell থেকে:

```powershell
Add-Content "$env:SystemRoot\System32\drivers\etc\hosts" "`r`n127.0.0.1 padma.isp.test meghna.isp.test surma.isp.test teesta.isp.test netzone.isp.test"
```

## Public ওয়েবসাইট

প্রতিটা ISP-র মূল ঠিকানা (`http://padma.isp.test/`) তার public পাতা: slogan, প্যাকেজ ও দাম, সেবা, যোগাযোগ। বদলাতে owner বা manager দিয়ে login করে **ওয়েবসাইট** (`/admin/website`) — লোগো upload, রং, লেখা, কোন প্যাকেজ দেখাবে, আর পাতা বন্ধ করা (তখন `/` সোজা login/dashboard-এ যায়)।

Padma-র পাতায় উদাহরণ হিসেবে ১০টা এলাকা, ৬টা BDIX সার্ভার লিংক (বানানো ঠিকানা), ৪টা প্রশ্নোত্তর আছে, আর "Home 20 Mbps" সবচেয়ে জনপ্রিয় হিসেবে দেখায়। এলাকার তালিকা আগে থেকে থাকলে seed এগুলো বদলায় না।

## ISP গুলো

| ঠিকানা | অবস্থা | কী আছে |
|---|---|---|
| `padma.isp.test` | active, Business plan, ৩ মাসের subscription payment | প্রায় ৩ মাসের পুরো ইতিহাস |
| `meghna.isp.test` | trial (নতুন) | ৪ জন গ্রাহক |
| `surma.isp.test` | subscription past due (grace চলছে) | ৮ জন গ্রাহক |
| `teesta.isp.test` | read-only (টাকা দেয়নি) | ৮ জন গ্রাহক, লেখা বন্ধ |

প্রতিটাতে মালিক: `owner@<slug>.isp.test` অথবা মোবাইল `01710000001` (padma), `…02` (meghna), `…03` (surma), `…04` (teesta)। Login-এর ঘরে email বা মোবাইল দুটোই চলে। (এই নম্বরগুলো `demo:seed --fresh` দিলে বসে।)

## Padma-র login

| login (`@padma.isp.test`) | কে |
|---|---|
| `owner`, `manager`, `accountant`, `support`, `operator`, `technician`, `network`, `auditor` | একেক role-এর staff |
| `collector`, `collector2` | মাঠের collector (`/collector`; প্রথমবার ফোন যোগ করে owner দিয়ে অনুমোদন দিতে হবে) |
| `reseller`, `reseller.staff` | Net Point reseller portal (`/reseller`) |

## কোন পাতায় কী দেখবেন (Padma, owner)

| পাতা | scenario |
|---|---|
| Customers | active, নতুন (সংযোগ হয়নি), left, blocked, corporate, বাংলা নাম, tag, NID ছবি |
| Billing | paid, partial, বাকি, void, credit note, write-off, হাতে বানানো invoice, late payer |
| Payments | counter cash (আজকের teller session খোলা, একদিন কম পড়েছে), bKash, Nagad, bank, collector, reversal, refund |
| Unmatched | forward হওয়া ৪টা SMS; একটায় গ্রাহকের suggestion আছে |
| Approvals | অপেক্ষায় একটা refund ও একটা promise, একটা না-করা অনুরোধ |
| Service | বকেয়ার জন্য বন্ধ/সীমিত লাইন, promise, exemption, block, pause, পরের মাসে package বদল, চালু outage |
| Tickets | open, assigned, closed |
| Collectors / Devices | cash হাতে, অনুমোদনের অপেক্ষায় hand-over ও একটা ফোন |
| Resellers | wallet, অপেক্ষায় top-up, মেয়াদ শেষ লাইন, একটা suspended reseller |
| Routers | ২টা router (shadow), online session, reconcile finding |
| SMS | credit ও পাঠানো বার্তার ইতিহাস (shadow, কিছু বাইরে যায় না) |
| Imports | column মেলানোর অপেক্ষায় একটা CSV |
| Compliance | CGNAT mapping (`100.64.1.0/24`) |
| Reports, Targets, Audit | উপরের সব থেকে |

Platform admin (`admin.isp.test`): `admin@`, `support@`, `billing@`, `devops@isp.test`। সব অবস্থার ISP, subscription, আর application (২টা review-এর অপেক্ষায়, ১টা email যাচাই বাকি, ১টা reject)।

## যা নেই

- আসল router নেই, তাই seed শেষে router-এর API credential ফাঁকা রাখা হয় (না হলে scheduler সব "down" করে দিত)।
- Online gateway (SSLCommerz/bKash) credential দেওয়া হয়নি।
- সব ISP shadow mode-এ: SMS বা router command বাইরে যায় না।
