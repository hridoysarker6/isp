# বাংলাদেশ বাজার: ফিচার বিশ্লেষণ

> প্রতিযোগী তুলনা সাধারণ জ্ঞান থেকে। ডেমো দেখে যাচাই করুন।

## A. Must-Have (এগুলো ছাড়া বিক্রি কঠিন)
### পেমেন্ট ও বিলিং
- bKash, Nagad, Rocket, Upay; aggregator: SSLCommerz, aamarPay, ShurjoPay
- Personal/Agent নম্বরের SMS parse করে TrxID auto-match (Android forwarder বা webhook)
- Portal-এ TrxID ভেরিফিকেশন, duplicate TrxID প্রতিরোধ
- VAT (বর্তমান রেট হিসাবরক্ষকের কাছে যাচাই), AIT, ডিসকাউন্ট, advance payment
- Join-date proration (configurable নিয়ম)
- Grace period ও "promise to pay"
- Connection fee, device deposit, refund/adjustment
- Static/Real IP, IPTV/CATV add-on

### Reseller / Sub-ISP
- ISP -> Reseller -> Sub-reseller -> Customer hierarchy
- Wallet/credit, wholesale rate, কমিশন
- Reseller dashboard, নিজস্ব ব্র্যান্ডিং
- Balance শেষ হলে নিয়ন্ত্রণ নীতি

### কালেকশন ও ফিল্ড
- Offline-first collector app, ডিজিটাল রসিদ, দৈনিক settlement
- Technician task, GPS, ছবি
- Customer map (GPS, tj box, fiber route)

### নেটওয়ার্ক
- FreeRADIUS + CoA/PoD
- Multi-vendor NAS (MikroTik, BDCOM, Huawei BRAS)
- OLT/ONU: status, Rx/Tx power, অফলাইন alert
- Hotspot/voucher
- Night package, FUP, burst, BDIX বনাম international speed
- MAC binding, IP pool

### কমপ্লায়েন্স
- NID/ছবি/ঠিকানা (KYC), এনক্রিপ্টেড স্টোরেজ
- BTRC সাবস্ক্রাইবার রিপোর্ট এক্সপোর্ট
- Upstream bandwidth cost বনাম revenue

### যোগাযোগ
- বাংলা Unicode SMS, masking/non-masking, tenant-wise gateway, SMS ক্রেডিট
- WhatsApp Business, Messenger বট, push notification
- UI/ইনভয়েস বাংলা + ইংরেজি

### সাপোর্ট/অ্যাডমিন
- Ticket (SLA, priority, auto-SMS)
- Inventory (router, ONU, cable, fiber)
- সরল accounting (আয়-ব্যয়, ledger, বেতন, P&L)
- Staff attendance ও কমিশন

## B. Differentiator
1. Smart collections: দেরির পূর্বাভাস, collector রুট সাজানো
2. Churn prediction
3. Network health dashboard ও mass-outage SMS
4. Outage হলে auto service credit
5. Customer portal/app: বিল, প্যাকেজ বদল, speed test, ticket
6. Referral ও loyalty
7. Migration wizard (Excel, MikroTik secrets, পুরোনো সফটওয়্যার)
8. White-label ও custom domain
9. Audit log ও role-based security
10. Analytics: ARPU, churn, collection rate, এলাকা-ওয়াইজ বকেয়া

## C. আপনার মূল প্ল্যানের তুলনায় যা বদলেছে
- Payment gateway ও SMS: Phase 6 থেকে Phase 4
- Reseller: Phase 6 থেকে core (সরল রূপ MVP-তে)
- নতুন যোগ: collector app, ticket, inventory, accounting, OLT/ONU, RADIUS, KYC, VAT, migration tool
