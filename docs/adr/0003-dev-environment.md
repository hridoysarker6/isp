# ADR-0003: Development পরিবেশ: Windows + jojo server, Linux-এ CI

অবস্থা: গৃহীত
তারিখ: ২০২৬-১২-০৫
সম্পর্কিত: CLAUDE.md, roadmap §৬ (পরিবেশ ও CI), ADR-0002

## প্রেক্ষাপট
ডেভেলপারের মেশিন Windows। সেখানে jojo server (`D:\server`) আগে থেকে চলছে, যা দেয়: nginx 1.26, PHP 8.5.12 (FPM, পোর্ট 9000), MySQL 8.4.2, Redis 5.0.14.1, Mailpit, mkcert SSL, `.test` TLD, আর প্রতি সাইটের জন্য worker (queue, scheduler; autostart)। Production হবে Linux।

২০২৬-১২-০৫-এ যাচাই করা: stack-এর `php.ini` দিয়ে PHP 8.6-এ দরকারি extension লোড হয় (pdo_mysql, mbstring, intl, openssl, sodium, gd, zip, curl, bcmath, fileinfo)। নেই: `pcntl`, `posix` (Windows PHP-তে কখনো থাকে না), `redis` (phpredis)।

## সিদ্ধান্ত
**লোকাল development jojo server-এ। Linux-নির্ভর সবকিছু (Horizon, job timeout, Redis 7) CI ও staging-এ যাচাই।**

### লোকাল সেটআপ
- সাইট `isp` → `isp.test` (SSL mkcert দিয়ে)।
- **Tenant subdomain:** tenant নির্ণয় subdomain দিয়ে, কিন্তু hosts ফাইলে wildcard চলে না। Scaffold-এর সময় ঠিক করুন: jojo-র DNS অপশন wildcard দেয় কি না; না দিলে কয়েকটি নির্দিষ্ট dev tenant (`demo.isp.test`, `acme.isp.test`) hosts-এ, আর central হোস্ট `central.isp.test`।
- **PHP CLI:** stack-এর ini ছাড়া CLI কোনো extension লোড করে না। টার্মিনালে `PHPRC=D:\server\etc\php\8.5.12` (বা jojo-র টার্মিনাল) ব্যবহার করুন, নইলে `artisan`/`composer` ভুল আচরণ করবে।
- **Redis ক্লায়েন্ট:** `predis/predis` (phpredis Windows-এ নেই)। শুরুতে সব পরিবেশে predis, যাতে লোকাল আর production একই আচরণ করে; phpredis-এ যাওয়া P9-এর লোড টেস্টের পরে বিবেচনা।
- **jojo worker (isp সাইটের প্রস্তাব):**

| নাম | কমান্ড |
|---|---|
| queue-high | `php artisan queue:work redis --queue=network-high,payments --tries=3` |
| queue-default | `php artisan queue:work redis --queue=billing,network-normal,network-low,sms,migration,reports,default --tries=3` |
| scheduler | `php artisan schedule:work` |
| reverb | `php artisan reverb:start` (realtime আসার পর) |
| vite | `npm run dev` (ঐচ্ছিক, টার্মিনালেও চালানো যায়) |

  কোড বদলের পর queue worker পুরোনো কোড ধরে রাখে: `php artisan queue:restart` বা jojo থেকে worker রিস্টার্ট।
- লোকাল ইমেইল Mailpit-এ। SMS ও gateway লোকালি সবসময় fake driver (`FakeSmsDevice`, `FakeGateway`; roadmap §৬)।

### Windows-এর সীমা ও প্রশমন
| সীমা | প্রভাব | প্রশমন |
|---|---|---|
| `pcntl`/`posix` নেই | Horizon ইনস্টল ও চালানো যায় না; `queue:work --timeout` কার্যকর হয় না | `composer.json`-এ `config.platform`-এ `ext-pcntl` ও `ext-posix` ঘোষণা, যাতে `laravel/horizon` Windows-এও install হয়। Horizon শুধু Linux-এ (CI, staging, production)। লোকালি `queue:work`। Timeout-নির্ভর টেস্ট CI-তে |
| Per-tenant concurrency | Horizon এটা দেয় না, Windows-এও নেই | অ্যাপের ভেতরে job middleware (Redis funnel; ADR-0002 #৫), তাই লোকালেও কাজ করে ও টেস্ট হয় |
| Redis 5 (পুরোনো Windows port) বনাম production Redis 7 | নতুন কমান্ড লোকালে নেই | Redis ৬.২+-এর কমান্ড সরাসরি ব্যবহার নয়; CI-তে Redis 7 |
| Windows filesystem case-insensitive | ক্লাস/ফাইলের নামের ভুল লোকালে ধরা পড়ে না | CI Linux-এ; PSR-4 autoload চেক |
| লাইন-এন্ডিং | CRLF diff ও স্ক্রিপ্ট ভাঙা | `.gitattributes`: `* text=auto eol=lf` |
| RouterOS ল্যাব | CHR লাগবে | P3-তে CHR VirtualBox/Hyper-V-এ বা আলাদা সার্ভারে (roadmap P0 ল্যাব) |

### CI ও অন্যান্য পরিবেশ
- CI Linux-এ: PHP 8.6, MySQL 8.4, Redis 7। চালায়: Pint, PHPStan, Pest (isolation স্যুট সহ), Horizon-নির্ভর ও timeout টেস্ট, OpenAPI diff, event schema টেস্ট, migration dry-run (roadmap §৬)।
- Git repo ও CI প্রদানকারী (যেমন GitHub Actions) scaffold-এর সাথে ঠিক হবে।
- Staging ও production: Linux, PHP-FPM, Horizon (supervisor-এর অধীনে)। Hosting এখনো খোলা (roadmap P0; NID ডেটা কোথায় রাখা যাবে তা আইনি প্রশ্ন খ.৪-এর উত্তরের ওপর নির্ভর করে)।

## ফলাফল
- ভালো: ডেভেলপার এখনকার পরিচিত stack-এই কাজ শুরু করতে পারে; নতুন কিছু ইনস্টল লাগে না।
- খারাপ: লোকাল আর production-এর মধ্যে পার্থক্য (Horizon, Redis সংস্করণ, OS)। প্রশমন: Linux CI বাধ্যতামূলক, CI সবুজ না হলে merge নয়।
- মানতে হবে: queue-সংক্রান্ত কোনো বৈশিষ্ট্য "লোকালে চলে" বলে ঠিক ধরা যাবে না, যতক্ষণ না CI-তে Horizon-এর নিচে চলে।

## বিবেচিত বিকল্প
- **WSL2 (Ubuntu):** production-এর সাথে মিল বেশি, Horizon লোকালে চলে; কিন্তু নতুন সেটআপ, আর ডেভেলপার jojo server পছন্দ করেন।
- **Docker (Sail):** মিল বেশি, কিন্তু মেশিনে Docker নেই, Windows-এ ধীর।
