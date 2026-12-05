# ISP SaaS Platform: প্ল্যান ইনডেক্স

## ভিশন
বাংলাদেশের ছোট থেকে মাঝারি ISP ও reseller নেটওয়ার্কের জন্য একটি multi-tenant SaaS, যা বিলিং, পেমেন্ট (bKash/Nagad), SMS, নেটওয়ার্ক অটোমেশন, collector ও সাপোর্ট এক জায়গায় দেয়।

## ডকুমেন্ট
| ফাইল | বিষয় |
|---|---|
| [01-market-features.md](01-market-features.md) | বাংলাদেশ বাজারের must-have ও differentiator ফিচার |
| [02-roadmap.md](02-roadmap.md) | Phase 0–9, milestone M0–M4, DoD ও GA গেট, সিদ্ধান্ত-ব্লকার, ঝুঁকি, সময় অনুমান |
| [03-architecture.md](03-architecture.md) | আর্কিটেকচার সিদ্ধান্ত ও ডিজাইন নির্দেশনা |
| [04-business-risks.md](04-business-risks.md) | প্রাইসিং, GTM, ঝুঁকি |
| [05-ui-design.md](05-ui-design.md) | UI/UX ডিজাইন ও [মকআপ](ui/mockup.html) |
| [06-switching-strategy.md](06-switching-strategy.md) | ISP কেন আমাদের সফটওয়্যারে আসবে: migration ও অফার |
| [07-migration-design.md](07-migration-design.md) | Migration পাইপলাইন, shadow mode, cutover, rollback |
| [08-db-schema.md](08-db-schema.md) | Central ও Tenant DB schema, ledger, ইনভ্যারিয়েন্ট |
| [09-configuration.md](09-configuration.md) | কনফিগারযোগ্য নিয়মের ক্যাটালগ, স্কোপ, ডিফল্ট |
| [10-billing-engine.md](10-billing-engine.md) | Billing engine: সাইকেল, proration, allocation, রিসেলার, suspend সিদ্ধান্ত |
| [11-payment-flow.md](11-payment-flow.md) | Payment ও webhook: gateway, SMS-forward auto-match, claim, reconcile |
| [12-suspension-state-machine.md](12-suspension-state-machine.md) | Suspension: holds, ladder, কমান্ড version, নিরাপত্তা বেষ্টনী, walled garden |
| [13-permission-matrix.md](13-permission-matrix.md) | Permission matrix: রোল, স্কোপ, লিমিট, maker-checker, রিসেলার/কাস্টমার/platform |
| [14-api-and-events.md](14-api-and-events.md) | API কনভেনশন ও এন্ডপয়েন্ট ক্যাটালগ, event ক্যাটালগ, outbox, realtime |
| [15-decision-pack.md](15-decision-pack.md) | সিদ্ধান্ত-প্যাক: হিসাবরক্ষক ও আইনজীবীর brief ও sign-off ফর্ম, P0 মাঠ-জরিপ, পাইলট যাচাই |
| [16-code-rules.md](16-code-rules.md) | কোড নিয়ম: ফোল্ডার গঠন, PHP/Laravel, টাকা ও সময়, Vue/TypeScript, টেস্ট, CI গেট, Git/PR, নিরাপত্তা চেকলিস্ট, শুধু-ফ্রি license নিয়ম |
| [ui/design-system.html](ui/design-system.html) | ডিজাইন সিস্টেমের জীবন্ত নমুনা: টোকেন, ব্যাজ, টাইপোগ্রাফি, component, light/dark, ব্র্যান্ড রঙ |
| [adr/](adr/README.md) | প্রযুক্তি-সিদ্ধান্তের রেকর্ড: Admin UI (Inertia + Vue), নিজস্ব tenancy, dev পরিবেশ, UI kit ও থিম |

## MVP সংজ্ঞা
Phase 1 থেকে 6 শেষ হলে (M2 Pilot Ready): পাইলট #১ (greenfield/খুব ছোট ISP) লাইভ, পাইলট #২ (switcher) shadow → আর্থিক cutover → রাউটার wave। বিস্তারিত ও ছোট করার বিকল্প: [02-roadmap.md](02-roadmap.md) §১.২, §৭।

## খোলা প্রশ্ন ও সিদ্ধান্ত
সব সিদ্ধান্ত-ব্লকার (কোনটি কোন ফেজের আগে, কোনটি নির্ধারিত) এক জায়গায়: [02-roadmap.md](02-roadmap.md) §৪। সংক্ষেপে এখনো খোলা:
- [ ] টার্গেট: ছোট ISP (৫০০–৫,০০০ ইউজার) নাকি বড় ISP/reseller নেটওয়ার্ক? (ঝোঁক: ছোট–মাঝারি)
- [ ] প্রথম NAS: শুধু MikroTik API, নাকি শুরু থেকেই RADIUS? (ঝোঁক: MikroTik; RADIUS হলে fail-open বাধ্যতামূলক)
- [ ] রাউটার-সংযোগ: VPN tunnel বসানো যাবে কি (P0 জরিপ; ফর্ম: 15 ডক §গ.১)
- [ ] bKash/Nagad মার্চেন্ট আবেদন শুরু হয়েছে কি?
- [ ] প্রথম SMS gateway কোনটি?
- [ ] Customer app: PWA নাকি Flutter? (SMS forwarder native Android নিশ্চিত)
- [ ] হিসাবরক্ষক: আয় স্বীকৃতি, VAT tax point, রিসেলার হিসাব-মডেল, উৎসে কর কর্তন (brief প্রস্তুত: 15 ডক অংশ ক)
- [ ] আইনি: IP-log retention, NAT log, BTRC রিপোর্ট, ডেটা সুরক্ষা (brief প্রস্তুত: 15 ডক অংশ খ)
- [ ] পাইলট: parity তালিকায় সই, নমুনা সংগ্রহ, suspend সময় যাচাই (15 ডক অংশ গ, ঘ)

## রিভিউ
২০২৬-১২-০৫-এ পুরো প্ল্যানের loophole রিভিউ হয়েছে ও সুপারিশ ডকগুলোতে প্রয়োগ হয়েছে (রাউটার-সংযোগ, আর্থিক cutover, shadow side-effect, recharge লিক, আয় স্বীকৃতি, money accounts, P7 ভাগ ইত্যাদি)। রিভিউ রিপোর্ট প্রকল্প ফোল্ডারের বাইরে রাখা আছে (`plan-review.md`)।
