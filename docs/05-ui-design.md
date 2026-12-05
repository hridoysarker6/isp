# UI/UX ডিজাইন

ক্লিকেবল মকআপ: [ui/mockup.html](ui/mockup.html) (ব্রাউজারে খুলুন)

## ১. ইউজার ও তাদের ইন্টারফেস
| ইউজার | ডিভাইস | ইন্টারফেস | মূল কাজ |
|---|---|---|---|
| SaaS Super Admin (আপনি) | ডেস্কটপ | Central panel | tenant, subscription, SMS ক্রেডিট, সাপোর্ট |
| ISP Owner/Admin | ডেস্কটপ | Admin panel | ড্যাশবোর্ড, রিপোর্ট, সেটিংস, স্টাফ |
| Billing/Support স্টাফ | ডেস্কটপ | Admin panel (সীমিত রোল) | কাস্টমার খোঁজা, পেমেন্ট, ticket |
| Collector | মোবাইল | PWA/Flutter, offline | বকেয়া তালিকা, ক্যাশ নেওয়া, রসিদ |
| Technician | মোবাইল | PWA/Flutter | installation/complaint টাস্ক, ONU পাওয়ার |
| Reseller | ডেস্কটপ + মোবাইল | Reseller panel | কাস্টমার, wallet, কমিশন |
| End Customer | মোবাইল (মূলত) | Portal/PWA | বিল দেওয়া, প্যাকেজ বদল, ticket |

## ২. ডিজাইন নীতি
1. **Mobile-first সর্বত্র:** ISP-র মালিক ও কালেক্টর ফোনেই বেশি কাজ করে। ডেস্কটপও responsive।
2. **খোঁজাই প্রধান:** প্রতি পেজে global search (নাম, মোবাইল, PPPoE ইউজার, ID, IP)। সাপোর্টের ৭০% কাজ কাস্টমার খুঁজে বের করা।
3. **এক ক্লিকে সাধারণ কাজ:** পেমেন্ট নেওয়া, suspend/reactivate, promise-to-pay, প্যাকেজ বদল customer পেজ থেকেই।
4. **বাংলা আগে:** Noto Sans Bengali / Hind Siliguri, বাংলা সংখ্যা ঐচ্ছিক, ভাষা টগল সবসময় দৃশ্যমান।
5. **স্ট্যাটাস শুধু রঙে নয়:** রঙ + আইকন + লেবেল (colorblind-safe)।
6. **কম ইন্টারনেটে চলবে:** হালকা JS, skeleton loading, cursor pagination, অফলাইন কিউ (collector)।
7. **বিপজ্জনক কাজে নিশ্চিতকরণ:** delete/suspend bulk অ্যাকশনে সংখ্যা দেখিয়ে confirm, সব কিছু audit log-এ।
8. **Dense but readable:** টেবিল-ভারী কাজের জন্য কমপ্যাক্ট ডেনসিটি, কিন্তু মোবাইলে কার্ড ভিউ।

## ৩. ডিজাইন সিস্টেম
- **ফন্ট:** Noto Sans Bengali + Inter/Segoe UI ফলব্যাক।
- **রঙ:** Primary indigo/teal; সফল সবুজ, সতর্ক অ্যাম্বার, ত্রুটি লাল, ইনফো নীল। Light ও dark থিম।
- **স্ট্যাটাস ব্যাজ:** Active (সবুজ), Due (অ্যাম্বার), Suspended (লাল), Pending/New (নীল), Expired (ধূসর)।
- **Component:** KPI card, data table (sticky header, bulk select, saved filters), drawer (দ্রুত ভিউ), stepper, timeline, toast, empty state।
- **Tech পরামর্শ:** Laravel + Inertia + Vue 3 (বা Livewire) + Tailwind। Admin ও portal একই component লাইব্রেরি। Collector/customer app প্রথমে PWA।

## ৪. Admin Panel সাইটম্যাপ
```
ড্যাশবোর্ড
কাস্টমার
  তালিকা | নতুন | KYC পেন্ডিং | Import
বিলিং
  ইনভয়েস | পেমেন্ট | Unmatched TrxID | TrxID বিরোধ | বকেয়া | Promise-to-pay | Suspension-ছাড় | ডিসকাউন্ট/রিফান্ড | ক্যাশ সেশন (কাউন্টার) | নম্বর-স্বাস্থ্য (bKash/Nagad)
নেটওয়ার্ক
  রাউটার (tunnel অবস্থা সহ) | PPPoE/অনলাইন | OLT/ONU | IP pool | Suspension কিউ | কমান্ড লগ | বাহ্যিক পরিবর্তন ও অচেনা secret
প্যাকেজ ও অফার
রিসেলার
  তালিকা | Wallet | কমিশন | সেটেলমেন্ট
কালেকশন (ফিল্ড)
  Collector | রুট/এলাকা | Daily settlement
সাপোর্ট
  Ticket | টাস্ক (technician) | Outage ঘোষণা
ইনভেন্টরি
অ্যাকাউন্টিং (আয়-ব্যয়, লেজার, বেতন)
SMS/নোটিফিকেশন (টেমপ্লেট, লগ, ক্রেডিট)
রিপোর্ট (ARPU, churn, collection, VAT, BTRC)
সেটিংস
  Branch/Zone/POP | রোল/পারমিশন | বিলিং নিয়ম | Gateway | SMS | ব্র্যান্ডিং | Audit log
```

## ৫. মূল স্ক্রিন

### ড্যাশবোর্ড
- KPI: Active, আজকের কালেকশন, মোট বকেয়া, এখন অনলাইন।
- Collection ট্রেন্ড (৩০ দিন), প্যাকেজ-ওয়াইজ ইউজার।
- Action চাহিদা কার্ড: Unmatched পেমেন্ট ও TrxID বিরোধ, KYC পেন্ডিং, অফলাইন রাউটার/ONU/tunnel, আজ suspend হবে কতজন, ভাঙা ব্যালান্স-চেইন, রাউটারে বাহ্যিক পরিবর্তন (owner)।
- Outage/alert ব্যানার।

### কাস্টমার তালিকা
- ফিল্টার: স্ট্যাটাস, এলাকা/POP, প্যাকেজ, reseller, বকেয়া রেঞ্জ। Saved filter।
- বাল্ক: SMS, suspend, প্যাকেজ বদল, এক্সপোর্ট।
- মোবাইলে কার্ড ভিউ।

### কাস্টমার ডিটেইল (সবচেয়ে গুরুত্বপূর্ণ পেজ)
- হেডার: নাম, ID, স্ট্যাটাস, বকেয়া, দ্রুত অ্যাকশন (পেমেন্ট নিন, Suspend/Activate, Promise to pay, প্যাকেজ বদল, SMS)।
- ট্যাব: ওভারভিউ | কানেকশন (একাধিক) | ইনভয়েস ও পেমেন্ট | সেশন/ব্যবহার | Ticket | KYC | টাইমলাইন/লগ।
- সাইডবার: লাইভ অবস্থা (অনলাইন, IP, uptime), ONU সিগন্যাল।

### পেমেন্ট ও Unmatched TrxID
- bKash/Nagad থেকে আসা কিন্তু ম্যাচ না হওয়া পেমেন্টের কিউ। কাস্টমার সাজেশনসহ এক ক্লিকে ম্যাচ।
- নিয়ম: confidence উচ্চ হলে auto-match, কম হলে ম্যানুয়াল।

### নেটওয়ার্ক
- রাউটার হেলথ, অনলাইন সংখ্যা, কমান্ড ব্যর্থতা কিউ (retry বাটন)।
- OLT/ONU: অফলাইন তালিকা, Rx পাওয়ার দুর্বল ONU হাইলাইট।

### Reseller
- Wallet ব্যালেন্স, নিচের কাস্টমার, কমিশন, টপ-আপ হিস্ট্রি, লো-ব্যালেন্স সতর্কতা।

### Collector মোবাইল অ্যাপ
- আজকের রুট ও বকেয়া তালিকা, দূরত্ব/এলাকা অনুযায়ী।
- ক্যাশ নিন -> রসিদ (SMS/প্রিন্ট) -> অফলাইনে সংরক্ষণ -> sync ইন্ডিকেটর।
- দিনের শেষে settlement স্ক্রিন।

### Customer Portal/App
- হোম: বর্তমান বিল, "এখনই পরিশোধ" (bKash/Nagad বাটন), মেয়াদ/বকেয়া তারিখ।
- প্যাকেজ বদল (এখনই / পরের সাইকেল), ইনভয়েস, ticket, speed test, রেফারেল।

### Super Admin (Central)
- Tenant তালিকা, subscription অবস্থা, SMS ক্রেডিট, impersonate, ফিচার ফ্ল্যাগ, ব্যবহার/রেভিনিউ।

## ৬. মূল UX ফ্লো
1. **নতুন কাস্টমার:** তথ্য -> NID/ছবি -> প্যাকেজ -> কানেকশন (PPPoE, router/POP) -> connection fee ও প্রথম বিল -> activation -> SMS।
2. **পেমেন্ট:** খুঁজুন -> amount/মাধ্যম -> allocation প্রিভিউ (কোন ইনভয়েস শোধ হবে) -> নিশ্চিত -> রসিদ -> অটো reactivate।
3. **Suspend অটো:** due date -> reminder -> grace -> restricted (সিস্টেম, অফিস সময়ে) -> কাস্টমার restricted পেজ ("বিল দিন"; কাস্টমার চেনা না গেলে ID/ফোন + OTP) বা SMS-এর পেমেন্ট লিংক -> পেমেন্টে অটো চালু।
4. **প্যাকেজ বদল:** immediate হলে proration প্রিভিউ; next cycle হলে তারিখসহ নিশ্চিতকরণ।

## ৭. অ্যাক্সেসিবিলিটি ও পারফরম্যান্স লক্ষ্য
- মধ্যম মানের Android-এ ৩ সেকেন্ডের মধ্যে ইন্টারঅ্যাক্টিভ।
- কনট্রাস্ট WCAG AA, ট্যাপ টার্গেট ≥ ৪৪px।
- অফলাইনে collector অ্যাপ সম্পূর্ণ কার্যকর।
