# Live server-এ তোলা ও আসল জিনিস দিয়ে test

## ১. Server

- Linux (Ubuntu LTS ধরে লেখা), nginx, PHP ৮.৫+ (extension: openssl, pdo_mysql, mbstring, curl, fileinfo, zip, intl), MySQL ৮, Redis, Composer, Node, supervisor।
- DNS: `example.com`, `admin.example.com`, আর `*.example.com` → server IP।
- SSL: wildcard certificate (`*.example.com`) লাগবে, তাই DNS challenge দিয়ে নিতে হয়।
- nginx root: প্রকল্পের `public/`; `server_name example.com *.example.com;`।
- সামনে Cloudflare বা load balancer থাকলে আগে জানান, trusted proxy সেট করতে হবে।

## ২. Database user

App প্রতিটা ISP-র জন্য আলাদা database ও user বানায়, তাই:

```sql
CREATE USER 'isp_app'@'localhost' IDENTIFIED BY '...';
GRANT ALL PRIVILEGES ON `isp\_%`.* TO 'isp_app'@'localhost' WITH GRANT OPTION;
GRANT CREATE USER ON *.* TO 'isp_app'@'localhost';
CREATE DATABASE isp_central CHARACTER SET utf8mb4;
```

## ৩. `.env`-এ যা বদলাতে হবে

```
APP_ENV=production
APP_DEBUG=false
APP_URL=https://example.com
TENANCY_BASE_DOMAIN=example.com
CENTRAL_HOST=admin.example.com
SESSION_SECURE_COOKIE=true
DB_USERNAME=isp_app
DB_PASSWORD=...
MAIL_MAILER=smtp
TENANT_MASTER_KEYS=k1:<base64>
TENANT_ACTIVE_MASTER_KEY=k1
```

Master key বানানো:

```bash
php -r "echo base64_encode(random_bytes(32)), PHP_EOL;"
```

> **Master key ও `APP_KEY`-র কপি server-এর বাইরে রাখুন।** হারালে router password, gateway key, NID ইত্যাদি আর কোনোভাবেই পড়া যাবে না।

## ৪. প্রথম install

```bash
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan key:generate
php artisan migrate --force
php artisan optimize
php artisan platform:create-user you@example.com "Your Name" owner
```

`storage/` ও `bootstrap/cache/` web user-এর লেখার অনুমতিতে দিন। **Live server-এ `demo:seed` চালাবেন না**, আর local-এর database কপি করবেন না (সব password `password`)।

Live server-এ ডেটা বসানোর নিয়ম: `php artisan db:seed --force` শুধু SaaS plan বসায় (নেই এমন code-ই যোগ করে, আপনার বদলানো দাম ছোঁয় না); ISP-র role, ledger account, setting তৈরি হয় ISP provision হওয়ার সময়; প্রথম owner `platform:create-user` দিয়ে। Demo seeder (`demo:seed`, `DemoSeeder`, `IspStory`) `APP_ENV` local/testing ছাড়া নিজেই থেমে যায়।

## ৫. সবসময় চলবে

cron:

```
* * * * * cd /var/www/isp && php artisan schedule:run >> /dev/null 2>&1
```

supervisor: `php artisan queue:work --tries=3 --max-time=3600` (অন্তত ২টা process)।

## ৬. পরের প্রতিবার update

```bash
git pull
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan migrate --force
php artisan tenants:migrate --sync
php artisan optimize
php artisan queue:restart
```

## ৭. যাচাই

```bash
php artisan live:check
php artisan tenant:backup
```

`live:check`-এ সব `ok` না হওয়া পর্যন্ত আসল ISP তুলবেন না। Backup-এর file অন্য জায়গায় কপি করার ব্যবস্থাও রাখুন (এটা app নিজে করে না)।

## ৮. প্রথম ISP

1. `admin.example.com` → Plans-এ অন্তত একটা active plan বানান (trial এটা থেকেই হয়)।
2. `example.com/register` থেকে আবেদন → email verify → admin approve।
3. নতুন ISP **shadow** অবস্থায় থাকে: কিছু বাইরে যায় না। নিচের test শেষ হলে Settings → **লাইভ করুন**।

## ৯. SMS test

1. SMS পাতা → SMS কোম্পানি: কোম্পানির API documentation থেকে address ও parameter। উদাহরণ:
   ```
   api_key=...
   senderid=...
   number={to}
   message={message}
   ```
   Bangla-র জন্য কোম্পানি আলাদা parameter চাইলে (যেমন `type=unicode`) সেটাও দিন।
2. "উত্তরের কোন লেখা থাকলে সফল" অবশ্যই পূরণ করুন, অনেক কোম্পানি ভুল হলেও HTTP 200 দেয়।
3. নিজের নম্বরে test SMS পাঠান। ফোনে Bangla ঠিক এলো কিনা, তা আলাদা করে template দিয়েও দেখুন (live করার পর)।
4. SMS credit যোগ করুন; credit শূন্য থাকলে মেসেজ আটকে থাকে।

## ১০. Payment gateway test

1. Money account বানান (যেখানে টাকা জমা হবে)।
2. Online payments → provider → **sandbox** credential → test connection → চালু করুন।
3. কাস্টমারের "বিল দিন" link থেকে sandbox payment; payment, invoice ও receipt মিলিয়ে দেখুন।
4. Callback address provider-এর panel-এ বসান।
5. তারপর live credential দিয়ে অল্প টাকার একটা আসল payment।

চালু আছে bKash ও SSLCommerz। **Nagad checkout এখনো হয়নি।** Refund gateway থেকে হাতে করতে হবে।

## ১১. MikroTik router test

আগে একটা **test router** দিয়ে করুন, চালু network-এ নয়।

1. Router-এ API-SSL (port 8729) চালু করুন, আলাদা API user বানান, firewall-এ শুধু server IP অনুমতি দিন।
2. Server থেকে router-এ পৌঁছানো যেতে হবে: public IP, অথবা server-এ নিজে WireGuard বসিয়ে। (আমাদের VPN concentrator এখনো বানানো হয়নি।)
3. Router যোগ → credential → test connection।
4. Discover (শুধু পড়ে) → সংযোগ মিলান → snapshot নিন → reconcile report দেখুন।
5. ISP live করুন, একটা মাত্র test সংযোগে block → unblock → package বদল পরীক্ষা করুন।
6. Router বন্ধ রেখে দেখুন command জমে থাকে এবং ফিরে এলে চলে।

MikroTik driver এখনো কোনো আসল router-এ চলেনি, এখানে সমস্যা পাওয়াটাই প্রত্যাশিত।

## ১২. যা live-এ test করা যাবে না

- SMS-forward দিয়ে bKash/Nagad auto-match: Android app এখনো বানানো হয়নি। আপাতত statement CSV বা হাতে match।
- Router-এর দিকের "বিল দিন" redirect (walled garden): router config আসল device-এ ঠিক করতে হবে।
