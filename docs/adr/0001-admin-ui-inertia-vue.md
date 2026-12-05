# ADR-0001: Admin UI: Inertia + Vue 3

অবস্থা: গৃহীত
তারিখ: ২০২৬-১২-০৫
সম্পর্কিত: [05-ui-design.md](../05-ui-design.md) §৩, [14-api-and-events.md](../14-api-and-events.md) §১, roadmap ব্লকার #২

## প্রেক্ষাপট
Admin panel টেবিল-ভারী (ফিল্টার, bulk select, drawer), বাংলা-ইংরেজি, কম ইন্টারনেটেও চলতে হবে (05 ডক §২)। Collector/technician অ্যাপ, customer portal আর রিসেলারের জন্য JSON API (14 ডক) এমনিতেই লাগবে। প্রশ্ন ছিল Admin UI-র জন্য Inertia, Livewire নাকি পূর্ণ SPA।

## সিদ্ধান্ত
**Laravel + Inertia (v2) + Vue 3 + Vite + Tailwind।**
- Vue 3 Composition API, `<script setup>`। TypeScript ডিফল্ট (prop-এর টাইপ থেকে টাকা/enum ভুল আগে ধরা পড়ে); P1 scaffold-এর আগে বাদ দিতে চাইলে এখানে নোট করুন।
- Page আর route সার্ভারে (Laravel route + Inertia response); ক্লায়েন্টে আলাদা router নেই।
- **Auth:** Admin page `web` guard-এর session ও CSRF দিয়ে। Global search, typeahead, live টেবিলের মতো async widget হয় Inertia partial reload, নয়তো `/api/v1` একই session cookie-তে (Sanctum stateful)। Admin-এর জন্য আলাদা token API নেই।
- **Controller নিয়ম:** Inertia controller আর API controller দুটোই thin, একই Service ও DTO ডাকে (CLAUDE.md)। Page prop-এ একই API Resource ক্লাস, যাতে টাকা সবসময় `amount_minor` পূর্ণসংখ্যা আর ফরম্যাট শুধু ক্লায়েন্টে (14 ডক §২.১)।
- **Permission:** shared prop-এ ব্যবহারকারীর permission তালিকা, রেকর্ডে `abilities` (14 ডক §২.১)। এগুলো শুধু বোতাম দেখানো/লুকানোর জন্য; আসল যাচাই সার্ভারে Policy/Gate-এ।
- **i18n:** Laravel lang ফাইলই একমাত্র উৎস; Vue-তে সেগুলো লোড (যেমন `laravel-vue-i18n`)। বাংলা সংখ্যা/তারিখ tenant setting অনুযায়ী একটি formatter-এ।
- **Realtime:** Reverb + Laravel Echo; চ্যানেল নাম ও অনুমোদন tenant-বদ্ধ (ADR-0002)।
- **কম ব্যান্ডউইথ:** প্রতি page আলাদা chunk (lazy page resolve), skeleton loading, cursor pagination, অপ্রয়োজনীয় prop নয় (lazy/deferred prop)।
- **SSR শুরুতে নয়।** Admin panel-এ SEO লাগে না; SSR node process-কেও tenant context দিতে হতো। Customer portal-এ দরকার হলে পরে আলাদা ADR।
- Admin, রিসেলার panel ও customer portal (web) একই Vue component লাইব্রেরি ব্যবহার করবে (05 ডক §৩)। Collector/customer PWA হলে সেটাও Vue, তবে `/api/v1` token দিয়ে (মোবাইল সিদ্ধান্ত #৪ খোলা)।

## ফলাফল
- ভালো: SPA-র মতো অনুভূতি, কিন্তু routing/auth/validation একবারই (Laravel-এ)। Admin-এর জন্য পুরো JSON API আগে বানাতে হয় না, তাই P1–P2 দ্রুত।
- ভালো: Vue component PWA/portal-এ পুনর্ব্যবহারযোগ্য।
- খারাপ: দুই ধরনের controller (Inertia ও API)। প্রশমন: দুটোই thin, ব্যবসায়িক যুক্তি শুধু Service-এ; arch test দিয়ে controller-এ DB/ledger কল নিষিদ্ধ।
- খারাপ: Node/Vite build ধাপ, frontend দক্ষতা লাগবে।
- মানতে হবে: page prop-এ কখনো সংবেদনশীল ক্ষেত্র (NID, router password, gateway key) পাঠানো যাবে না; Resource ক্লাসে স্পষ্ট allowlist।

## বিবেচিত বিকল্প
- **Livewire:** সব PHP-তে, কিন্তু প্রতি ইন্টারঅ্যাকশনে সার্ভার round trip (দুর্বল নেটওয়ার্কে ধীর), PWA/অফলাইন collector-এ component পুনর্ব্যবহার কঠিন।
- **পূর্ণ SPA + `/api/v1`:** API একটাই থাকে, কিন্তু শুরুতেই পুরো admin API, ক্লায়েন্ট routing ও auth-প্রবাহ দ্বিগুণ কাজ।
