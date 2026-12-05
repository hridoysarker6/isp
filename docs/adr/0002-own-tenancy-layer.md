# ADR-0002: Tenancy: নিজস্ব লেয়ার (লাইব্রেরি নয়)

অবস্থা: গৃহীত
তারিখ: ২০২৬-১২-০৫
সম্পর্কিত: [03-architecture.md](../03-architecture.md) "Tenancy", [08-db-schema.md](../08-db-schema.md) §১.১, CLAUDE.md, roadmap ব্লকার #৩

## প্রেক্ষাপট
প্রতি ISP-র আলাদা DB, central DB আলাদা। CLAUDE.md-এ isolation-এর পথগুলো নির্দিষ্ট: HTTP, queue job, cache/lock key, storage path, broadcast চ্যানেল, scheduled command, পরে Octane। সাথে প্রতি tenant-এর আলাদা data key (envelope encryption) আর per-tenant queue concurrency। কোনো লাইব্রেরি নিলে এগুলোর কিছু তার নিয়মে চলবে, আর Laravel 13 / PHP 8.5 সমর্থনের জন্য তার রিলিজের অপেক্ষা করতে হবে।

## সিদ্ধান্ত
`app/Domain/Tenancy`-তে নিজস্ব, পাতলা লেয়ার। শুধু database-per-tenant মোড; single-DB মোড বা অন্য সাধারণ ফিচার নয়।

### উপাদান
| # | উপাদান | কাজ ও নিয়ম |
|---|---|---|
| 1 | `TenantContext` | বর্তমান tenant (immutable `CurrentTenant`: id, uuid, DB config, `operating_mode`, status)। `run(Tenant, Closure)` context বসায় এবং শেষে সবসময় আগের অবস্থায় ফেরায় (try/finally)। Context বদলালে নিচের সব bootstrapper চলে, শেষে উল্টো ক্রমে reset |
| 2 | `IdentifyTenant` middleware | হোস্ট → central `tenant_domains` (central cache-এ অল্প TTL)। অচেনা হোস্ট 404। Header বা query থেকে tenant কখনো নয় (14 ডক §১)। Central হোস্টের route group আলাদা, সেখানে tenant context নেই। tenant `status` (readonly/suspended) এখানেই পড়া হয় |
| 3 | DB bootstrapper | `tenant` connection runtime-এ কনফিগার ও `DB::purge('tenant')`। Tenant model ডিফল্ট `tenant` connection, central model স্পষ্টভাবে `central`। **Fail closed:** context ছাড়া `tenant` connection-এর কনফিগ অবৈধ, তাই ভুল করে query হলে চুপচাপ অন্য DB নয়, exception |
| 4 | Queue | `Queue::createPayloadUsing` প্রতিটি payload-এ `tenant_uuid` যোগ করে। `JobProcessing` listener job **unserialize হওয়ার আগেই** context বসায় (তাই `SerializesModels` সঠিক DB থেকে model আনে; job middleware-এ বসালে দেরি হয়ে যায়)। `JobProcessed`/`JobFailed`/`JobExceptionOccurred`-এ reset ও connection purge। Central job `CentralJob` interface দিয়ে চিহ্নিত, এতে tenant থাকে না। terminated tenant-এর job ফেলে দেওয়া ও লগ |
| 5 | Per-tenant concurrency | Job middleware (`TenantConcurrencyLimit`): Redis funnel, key `t:{uuid}:q:{queue}`, সীমা queue অনুযায়ী। Horizon-এর ওপর নির্ভর করে না (Horizon queue ধরে ভাগ করে, tenant ধরে নয়; ADR-0003) |
| 6 | Cache, lock, rate limiter | Context বদলালে cache store-এর prefix `t:{uuid}:`, তাই সাধারণ `Cache::`/`Cache::lock()`/RateLimiter আপনা-আপনি tenant-বদ্ধ। Central-এর জন্য আলাদা named store `central`। Domain কোডে সরাসরি `Redis::` নিষিদ্ধ (arch test); দরকার হলে tenant prefix দেওয়া wrapper |
| 7 | Storage | `tenant` disk-এর root `tenants/{uuid}/`। NID ছবি tenant data key-তে এনক্রিপ্টেড। Public URL নয়, শুধু signed temporary URL |
| 8 | Broadcast | চ্যানেল নাম `tenant.{uuid}.…`। চ্যানেল auth: চ্যানেলের uuid = context-এর uuid এবং ব্যবহারকারী এই tenant-এর |
| 9 | Scheduler | Scheduler-এ শুধু central কমান্ড (`tenants:dispatch {job}`)। এটি central DB থেকে active tenant তালিকা নেয় এবং প্রতি tenant-এর জন্য আলাদা job dispatch করে, নির্ধারিত jitter (hash(tenant+job)) ও run-key (tenant+job+period) সহ। Scheduler process-এ কোনো tenant query নয় |
| 10 | Migration | `database/migrations/central` ও `database/migrations/tenant`। `tenants:migrate` queued ও batched, প্রতি tenant-এ lock, ফল `tenant_migration_runs` ও `tenants.schema_version`-এ; একজন ব্যর্থ হলে বাকিরা চলে |
| 11 | Provisioning | queued, প্রতিটি ধাপ idempotent (`tenant_provisioning_runs`): DB ও DB user তৈরি (শুধু নিজের DB-তে অধিকার) → migrate → seed → data key তৈরি ও মোড়ানো → admin → active |
| 12 | Encryption | Context বদলালে tenant model-এর encrypted cast tenant data key-এর encrypter পায় (`Model::encryptUsing`)। Central model-এর encrypted ক্ষেত্র (যেমন `tenants.db_password`) আলাদা `CentralEncrypted` cast-এ, যা সবসময় central key ব্যবহার করে, যাতে tenant context-এ থেকেও central ক্ষেত্র ভুল key-তে এনক্রিপ্ট না হয়। Key rotation-এর জন্য ciphertext-এ key version থাকে (`tenant_data_keys`, 08 ডক) |
| 13 | Log | প্রতিটি log context-এ `tenant_uuid` ও `correlation_id` |
| 14 | State reset | Context-নির্ভর সব singleton-এর তালিকা একটি reset hook-এ; Octane চালুর আগে এই তালিকাই পরীক্ষা হবে |

### টেস্ট (P1 Exit গেট)
- Isolation স্যুট: 03 ডকের সব পথ (HTTP, queue, cache/lock, storage, broadcast, scheduler)। প্রতিটির জন্য অন্তত একটি "tenant A-র context-এ tenant B-র ডেটা পাওয়া যায় না" টেস্ট।
- Pest arch test: tenant model `TenantModel`-কে extend করে, central model `CentralModel`-কে; Tenancy মডিউলের বাইরে `central` connection বা `Redis::` সরাসরি নয়; event consumer `LedgerService` ডাকে না।
- Queue টেস্ট: tenant A-র job চলার পর একই worker-এ tenant B-র job A-র কোনো state (connection, cache prefix, encrypter, disk) পায় না।
- Laravel আপগ্রেডের প্রতিটি PR-এ পুরো isolation স্যুট (আমরা queue payload, cache prefix-এর মতো framework hook-এর ওপর নির্ভর করি)।

## ফলাফল
- ভালো: isolation-এর প্রতিটি পথ আমাদের নিয়ন্ত্রণে ও টেস্টে; লাইব্রেরির রিলিজ বা তার অপ্রয়োজনীয় ফিচারের ওপর নির্ভরতা নেই।
- ভালো: envelope encryption, per-tenant concurrency, `operating_mode` গার্ড একই context থেকে চলে।
- খারাপ: বাগ আমাদের নিজের, আর এটা নিরাপত্তা-সংবেদনশীল। প্রশমন: Tenancy মডিউলে দুই-জন রিভিউ (roadmap §৬), isolation স্যুট সবুজ না হলে merge নয়, পেন-টেস্টে আলাদা নজর।
- খারাপ: framework-এর ভেতরের hook বদলালে আমাদের ঠিক করতে হবে। প্রশমন: উপরের আপগ্রেড-টেস্ট।
- আনুমানিক আকার ছোট (কয়েক ডজন ক্লাস), P1-এর ৪–৬ সপ্তাহের মধ্যে ধরা আছে।

## বিবেচিত বিকল্প
- **`stancl/tenancy`:** queue/cache/filesystem bootstrapper তৈরি আছে, কিন্তু Laravel 13 সমর্থন যাচাই করতে হতো, আর encryption-key ও per-tenant concurrency তবু নিজেদের লিখতে হতো। তার অনেক ফিচার (single-DB মোড, ইত্যাদি) আমাদের লাগে না।
- **`spatie/laravel-multitenancy`:** হালকা, কিন্তু queue ও cache isolation-এর অংশ তবু নিজেদের যোগ করতে হতো; লাভ কম।
