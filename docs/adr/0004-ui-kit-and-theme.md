# ADR-0004: UI kit ও থিম: shadcn-vue + নিজস্ব টোকেন

অবস্থা: গৃহীত
তারিখ: ২০২৬-১২-০৫ (একই দিনে চেহারা অংশ সংশোধিত, কোনো কোড লেখার আগে)
সম্পর্কিত: [ADR-0001](0001-admin-ui-inertia-vue.md), [05-ui-design.md](../05-ui-design.md) §৩, [ui/design-system.html](../ui/design-system.html), [16-code-rules.md](../16-code-rules.md) §৫

## প্রেক্ষাপট
Inertia + Vue 3 নির্ধারিত (ADR-0001)। এখন ঠিক করতে হবে component কোথা থেকে আসবে আর দেখতে কেমন হবে। প্রয়োজন (05 ডক): বাংলা-প্রথম টাইপোগ্রাফি, ঘন কিন্তু পাঠযোগ্য টেবিল, light/dark, রঙ + আইকন + লেবেলে স্ট্যাটাস, WCAG AA, কম ইন্টারনেটে হালকা, আর ISP-র নিজের ব্র্যান্ডের রঙ (white-label)।

## সিদ্ধান্ত
### Component
- **Laravel-এর অফিসিয়াল Vue starter kit থেকে scaffold** (Inertia + Vue 3 + TypeScript + Tailwind + shadcn-vue)। Scaffold-এর সময় যাচাই করুন kit এখনো এই stack দেয়; auth অংশ আমাদের tenancy ও 2FA/OTP অনুযায়ী বদলাতে হবে।
- **shadcn-vue** (Reka UI primitive-এর ওপর): component-এর কোড আমাদের repo-তে কপি হয়, তাই density, বাংলা ফন্ট ও টোকেন পুরো নিয়ন্ত্রণে; Reka UI কীবোর্ড ও screen reader সামলায়।
- **TanStack Table** (Vue): `AppDataTable`-এর ভিত্তি (sticky header, bulk select, column দেখানো/লুকানো, saved filter; সার্ভার-সাইড cursor pagination)।
- **আইকন:** lucide (`lucide-vue-next`), শুধু যা লাগে import।
- **Toast:** shadcn-vue-এর Sonner। **Chart:** ড্যাশবোর্ড বানানোর সময় (P2) ঠিক হবে, শুধু সেই page-এ lazy load।
- **শুধু ফ্রি ও ওপেন-সোর্স** (২০২৬-১২-০৫, মালিকের সিদ্ধান্ত): কোনো পেইড template, UI kit বা component লাইব্রেরি নয়। Vuexy, Metronic ও Tailwind Plus বিবেচনা করে বাদ দেওয়া হয়েছে (নিচে "বিবেচিত বিকল্প")। সব নির্ভরতা permissive license-এর (16 ডক §১০)।
- **রেডিমেড অংশ কোথা থেকে:** shadcn-vue-র ফ্রি blocks (sidebar-সহ dashboard, data table, login), আর Laravel Vue starter kit-এর তৈরি auth ও settings পেজ। MIT license-এর ফ্রি admin template (যেমন TailAdmin Vue-এর community edition) শুধু layout-এর ধারণা নিতে; কোড নিলে license যাচাই করে `THIRD_PARTY_NOTICES`-এ উৎস লিখতে হবে।

### থিম
- নিজস্ব টোকেন, CSS variable হিসেবে (`resources/css/app.css`, Tailwind-এর `@theme`)। মান: 05 ডক §৩; জীবন্ত নমুনা: [ui/design-system.html](../ui/design-system.html)।
- **চেহারা: আধুনিক, হালকা, শান্ত** (একই দিনে সংশোধিত, কোড লেখার আগে; চাহিদা "modern ও user friendly")। হালকা sidebar আর ভাসমান সাদা প্যানেল (inset layout), নরম কোণ (৮/১৪/১৮px), border-এর সাথে খুব হালকা ছায়া, একটিমাত্র উজ্জ্বল রঙ (indigo `#4f46e5`)। প্রথম খসড়ার গাঢ় নেভি sidebar বাদ, কারণ সেটা পুরোনো admin-template-এর মতো দেখায়।
- **ব্যবহার-বান্ধবতা ডিজাইনের অংশ:** "পেমেন্ট নিন" সব পেজে, command palette, ড্যাশবোর্ডে "আজ যা করতে হবে", প্রতিটি অবস্থার কারণ, কাজের আগে "যা হবে" প্রিভিউ, বড় লেখা মোড। নিয়ম ও মাপার পরীক্ষা: 05 ডক §৩.৯ ও §৭।
- Light ও dark, `.dark` class দিয়ে; ব্যবহারকারীর পছন্দ `ui.theme` (light/dark/auto)।
- **ফন্ট:** Inter (ইংরেজি ও অঙ্ক) + Noto Sans Bengali (বাংলা), নিজেদের সার্ভার থেকে woff2, subset ও `unicode-range` সহ। Production-এ Google Fonts CDN নয় (কম ব্যান্ডউইথ, গোপনীয়তা)।
- **White-label:** tenant বদলাতে পারে শুধু logo আর `--primary` রঙ, তাও ৮টি যাচাই-করা preset থেকে (indigo, blue, teal, green, purple, magenta, orange, slate; প্রতিটির light ও dark রূপ AA কনট্রাস্টে পরীক্ষিত)। ইচ্ছামতো hex নয়, কারণ খারাপ রঙে লেখা পড়া যায় না। স্ট্যাটাসের রঙ (success, warning, danger, info) কেউ বদলাতে পারে না, যাতে "লাল = কাটা" সব ISP-তে একই থাকে।

## ফলাফল
- ভালো: component আমাদের নিজস্ব কোড, কোনো ভারী UI লাইব্রেরি বা লাইসেন্সের বাঁধন নেই; Laravel starter kit-এর সাথে মিল, তাই আপগ্রেড ও উদাহরণ সহজ।
- ভালো: টোকেনে সব রঙ, তাই dark mode ও white-label একই জায়গা থেকে।
- খারাপ: data table, stepper, timeline-এর মতো জটিল component আমাদের নিজেদের গুছিয়ে নিতে হবে (PrimeVue-তে তৈরি থাকত)।
- খারাপ: shadcn-vue component আপগ্রেড স্বয়ংক্রিয় নয় (কপি করা কোড); প্রশমন: `components/ui/`-এ page-নির্দিষ্ট বদল নিষিদ্ধ (16 ডক §৫), তাই নতুন সংস্করণ মেলানো সহজ।

## বিবেচিত বিকল্প
- **PrimeVue:** শক্তিশালী DataTable ও অনেক তৈরি component, কিন্তু আলাদা থিম-ব্যবস্থা, বান্ডেল ভারী, Tailwind টোকেনের সাথে দ্বৈত ব্যবস্থা।
- **Vuetify:** Material চেহারা, Tailwind নয়, ঘন টেবিলে জায়গা বেশি নেয়।
- **কেনা admin template (সাধারণভাবে):** পেইড SaaS-এ Extended license লাগে, অনেক অপ্রয়োজনীয় JS, নিজস্ব ডিজাইন-ব্যবস্থা বাংলা টাইপোগ্রাফি ও আমাদের টোকেনের সাথে সংঘাত করে, আর আপগ্রেড zip থেকে হাতে মেলাতে হয়। মালিক পেইড কিছু না নেওয়ার সিদ্ধান্ত দিয়েছেন।
- **Vuexy:** Vue ভার্সন Vuetify-ভিত্তিক, বিক্রেতার কথায় Inertia সমর্থন নেই; নিলে ADR-0001 (Inertia) ও এই ADR (Tailwind/shadcn-vue) দুটোই বদলাতে হতো। Extended license লাগত।
- **Metronic 9:** Tailwind-ভিত্তিক (মিল ভালো), কিন্তু Vue ভার্সন নেই (HTML, React, Next.js); HTML থেকে Vue-তে নিজেদের রূপান্তর করতে হতো। Extended license লাগত।
- **Tailwind Plus:** পেইড SaaS-এ ব্যবহারের অনুমতি আছে, Vue block-ও আছে, কিন্তু পেইড।
