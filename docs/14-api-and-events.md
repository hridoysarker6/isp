# API ও Event তালিকা

সম্পর্কিত: [13-permission-matrix.md](13-permission-matrix.md) (permission কোড), [10-billing-engine.md](10-billing-engine.md), [11-payment-flow.md](11-payment-flow.md), [12-suspension-state-machine.md](12-suspension-state-machine.md), [08-db-schema.md](08-db-schema.md)
> এটি **চুক্তি-খসড়া**। বাস্তবায়নে OpenAPI স্পেক কোড থেকে তৈরি হবে (single source), আর event catalog কোডে enum + JSON schema হিসেবে থাকবে; এই ডক সেগুলোর পাঠযোগ্য রূপ।

## ১. পরিধি ও সারফেস
| সারফেস | Base | ব্যবহারকারী | প্রমাণীকরণ |
|---|---|---|---|
| **Staff API** | `/api/v1` | Collector/Technician অ্যাপ; Admin panel-এর async widget (search, typeahead) | Admin: Inertia-র একই session cookie (Sanctum stateful); অ্যাপ: personal access token + ability |
| **Admin web** | Inertia page (`web` route) | ISP স্টাফ | session + CSRF; JSON API নয় ([ADR-0001](adr/0001-admin-ui-inertia-vue.md)) |
| **Customer Portal API** | `/api/v1/portal` | কাস্টমার (web/PWA/অ্যাপ) | OTP লগইন → token |
| **Reseller API** | `/api/v1/reseller` | রিসেলার ও কর্মী | লগইন + 2FA (ঐচ্ছিক) |
| **Central API** | `/central/api/v1` | Platform Owner/Support/Billing/DevOps | আলাদা guard, 2FA বাধ্যতামূলক |
| **Inbound hooks** | `/hooks/{provider}/{tenant_token}`, `/ingest/sms` | gateway, SMS forwarder ডিভাইস | signature/HMAC/টোকেন |
| **Realtime** | WebSocket (Reverb) | admin/অ্যাপ | চ্যানেল অনুমোদন |
| **Outbound webhooks** (পরে) | ISP-র URL-এ | ISP-র সিস্টেম | HMAC স্বাক্ষর |

**Tenant নির্ধারণ:** হোস্ট/ডোমেইন থেকে (`isp.example.com` → tenant)। ক্লায়েন্ট-পাঠানো tenant header ভরসা নয়। Central API আলাদা হোস্ট।

## ২. সাধারণ নিয়ম
### ২.১ অনুরোধ/উত্তর
- JSON, UTF-8, `Accept-Language: bn|en` (বার্তা ও ক্ষেত্র-লেবেল)।
- **ID:** বাইরে সবসময় `uuid` (ULID); ভেতরের auto-increment ID কখনো নয় (enumeration রোধ)।
- **টাকা:** `{"amount_minor": 50000, "currency": "BDT"}` (পূর্ণসংখ্যা পয়সা); UI ফরম্যাট ক্লায়েন্টে।
- **তারিখ:** ব্যবসায়িক `DATE` = `2026-12-15` (tenant টাইমজোন); টাইমস্ট্যাম্প = UTC ISO‑8601 (`2026-12-15T09:30:00Z`)।
- **Enum:** ছোট snake_case স্ট্রিং; নতুন মান যোগ হলে ক্লায়েন্ট অজানা মান সহ্য করবে।
- **Resource envelope:** `{ "data": ..., "meta": ... }`; তালিকায় `meta.next_cursor`।
- **অধিকার-ইঙ্গিত:** কাস্টমার/ইনভয়েস রেসপন্সে `abilities: {"can_suspend": true, "can_refund": false}` (UI বোতাম দেখাতে; সার্ভার তবু যাচাই করে)।

### ২.২ তালিকা, ফিল্টার, সার্চ
- **Cursor pagination** (`?limit=50&cursor=...`), সর্বোচ্চ limit ১০০।
- ফিল্টার: `filter[status]=active&filter[pop]=uuid&filter[expires_before]=2026-12-20`।
- সর্টিং: `sort=-created_at`। সার্চ: `q=` (নাম/ফোন/ID/PPPoE/IP)।
- রিপোর্ট/এক্সপোর্ট **অ্যাসিঙ্ক** (নিচে)।

### ২.৩ Idempotency
- **আর্থিক ও ঘটনা-সৃষ্টিকারী POST-এ `Idempotency-Key` header বাধ্যতামূলক** (payments, recharges, refunds, reversals, wallet adjust, topups, invoices, package-change, holds, bulk SMS)।
- সংরক্ষণ `idempotency_keys` (scope = tenant+user+route, `request_hash`, রেসপন্স, মেয়াদ ডিফল্ট ৭ দিন)।
- একই key + একই body → আগের রেসপন্স পুনরুত্পাদন (`Idempotent-Replayed: true`)।
- একই key + ভিন্ন body → `422 idempotency.key_reuse`।
- প্রথম অনুরোধ চলমান → `409 idempotency.in_progress`।
- Collector sync: `client_batch_uuid` ও প্রতি আইটেমে `client_uuid`।

### ২.৪ ত্রুটি (RFC 7807 `application/problem+json`)
```json
{
  "type": "https://docs.example/errors/payment.duplicate_trx",
  "title": "এই TrxID আগেই ব্যবহৃত",
  "status": 409,
  "code": "payment.duplicate_trx",
  "detail": "bkash:BK7F29X1 পূর্বে গৃহীত",
  "errors": {"trx_id": ["..."]},
  "correlation_id": "01J..."
}
```
**স্ট্যাটাস ব্যবহার:** `400` ভুল ফরম্যাট · `401` অপ্রমাণীকৃত/টোকেন শেষ · `403` অনুমতি নেই (`permission.denied`) · `404` নেই বা স্কোপের বাইরে · `409` বিরোধ (ডুপ্লিকেট, state) · `422` যাচাই ব্যর্থ · `423` অস্থায়ী লক (hold) · `429` rate limit · `502/503` বাহ্যিক নির্ভরতা (router/gateway)।
### ২.৫ ডোমেইন ত্রুটি কোড (নির্বাচিত)
| code | HTTP | অর্থ |
|---|---|---|
| `permission.denied` | 403 | অনুমতি/স্কোপ নেই |
| `permission.needs_approval` | **202** | সীমার বাইরে, `approval_request` তৈরি হয়েছে (রেসপন্সে `approval.id`) |
| `permission.step_up_required` | 401 | পুনঃযাচাই দরকার (`step_up.methods`) |
| `tenant.readonly` | 403 | SaaS read-only মোড (টাকা-প্রবেশ ও reactivation এন্ডপয়েন্টে কখনো নয়) |
| `tenant.shadow_mode` | 409 | shadow মোডে বাহ্যিক side-effect (SMS পাঠানো, intent, রাউটার লেখা) চাওয়া হয়েছে |
| `payment.trx_conflict` | 409 | ম্যানুয়াল TrxID-এর সাথে আসা পেমেন্টের amount/প্রেরক মেলেনি, বিরোধ কিউতে |
| `teller.session_required` | 409 | কাউন্টার নগদের জন্য খোলা teller session নেই |
| `feature.disabled` | 403 | প্ল্যানে/ফ্ল্যাগে বন্ধ |
| `payment.duplicate_trx` | 409 | একই provider+TrxID |
| `payment.amount_mismatch` | 422 | verify-এ amount ভিন্ন |
| `payment.not_reversible` | 409 | window শেষ বা রিফান্ডেড |
| `invoice.not_payable` | 409 | void/paid |
| `recharge.insufficient_wallet` | 422 | wallet < দাম |
| `recharge.max_advance_exceeded` | 422 | `validity.max_advance_months` |
| `service.blocked_by_other_hold` | 409 | অন্য hold আছে, চালু করা যাবে না |
| `service.exempt` / `service.promise_limit` | 422 | নীতি লঙ্ঘন |
| `reseller.funds_insufficient` | 422 | wallet ও credit limit |
| `router.unreachable` | 503 | কমান্ড queued, তাৎক্ষণিক নয় |
| `network.command_superseded` | 409 | পুরোনো সংস্করণ |
| `idempotency.*` | 409/422 | উপরে |
| `limit.exceeded` | 422 | রোল লিমিট (approval ছাড়া অসম্ভব হলে) |
| `validation.failed` | 422 | সাধারণ |

### ২.৬ অ্যাসিঙ্ক অপারেশন
দীর্ঘ কাজ (এক্সপোর্ট, import, বাল্ক SMS, প্রভিশনিং, রিপোর্ট): `202 Accepted` + `{"operation": {"id","status","progress","result_url"}}`; `GET /operations/{id}` পোল বা realtime চ্যানেলে।

### ২.৭ Concurrency
- সম্পাদনযোগ্য রিসোর্সে `ETag`/`version`; `PATCH`-এ `If-Match`; অমিলে `412`।
- কাস্টমার/ইনভয়েসে লেখার সময় সার্ভারে row-lock (10 ডক)।

### ২.৮ Rate limit (প্রস্তাবিত ডিফল্ট)
| সারফেস | সীমা |
|---|---|
| Staff API | ৬০০/মিনিট/ইউজার |
| লগইন/OTP | ৫/মিনিট/আইডেন্টিটি, ২০/ঘণ্টা/IP, ব্যর্থতায় লক |
| Portal | ১২০/মিনিট/কাস্টমার; পেমেন্ট ইনটেন্ট ১০/ঘণ্টা |
| Claims | ১০/দিন/কাস্টমার |
| Inbound hooks | provider অনুযায়ী উচ্চ, কিন্তু IP/টোকেন-ভিত্তিক গার্ড |
| SMS ingest | ডিভাইস-প্রতি ১২০/মিনিট |
| Central | ৩০০/মিনিট |
হেডার: `X-RateLimit-Limit/Remaining`, `Retry-After`।

### ২.৯ ভার্সন ও অ্যাপ সামঞ্জস্য
- URL ভার্সন `/v1`; additive পরিবর্তন সামঞ্জস্যপূর্ণ; ভাঙা পরিবর্তন `/v2` + `Sunset` header ও ≥ ৬ মাস সময়।
- মোবাইল: `X-App-Version`; `GET /version` ন্যূনতম/সুপারিশকৃত সংস্করণ; ন্যূনতমের নিচে `426` ও জোরপূর্বক আপডেট (অফলাইন অ্যাপে sync ফরম্যাট ভাঙা এড়াতে)।

### ২.১০ কাঠামো (CLAUDE.md-র সাথে মিল)
`Route → FormRequest (validation) → Controller (একটি Service মেথড) → Service (policy, transaction, events) → Repository`। Controller-এ ব্যবসায়িক যুক্তি নয়; Service DTO ফেরত দেয়; API Resource রূপান্তর করে।

## ৩. Staff API: এন্ডপয়েন্ট ক্যাটালগ
সংক্ষেপ: **I** = `Idempotency-Key` বাধ্যতামূলক · **A** = অ্যাসিঙ্ক (202) · **AP** = সীমার বাইরে approval-সম্ভব · **S** = step-up দরকার · permission কোড 13 ডক থেকে।

### ৩.১ Auth ও প্রোফাইল
| Method | Path | Permission | নোট |
|---|---|---|---|
| POST | `/auth/login` | — | 2FA ধাপ সহ |
| POST | `/auth/2fa/verify` | — | |
| POST | `/auth/otp/request` / `/auth/otp/verify` | — | collector/technician অ্যাপ |
| POST | `/auth/step-up` | লগইন | জানালা `security.step_up.window_min` |
| POST | `/auth/logout` | লগইন | |
| GET | `/me` | লগইন | রোল, permissions, scopes, limits, features, সেটিংস-সংক্ষিপ্ত |
| POST/DELETE | `/auth/devices`, `/auth/devices/{id}` | লগইন / `users.manage` | ডিভাইস নিবন্ধন/বাতিল |
| GET | `/version` | — | অ্যাপ ন্যূনতম সংস্করণ |

### ৩.২ কাস্টমার
| Method | Path | Permission | নোট |
|---|---|---|---|
| GET | `/search?q=` | `customers.view` | global সার্চ (নাম/ফোন/ID/PPPoE/IP) |
| GET | `/customers` | `customers.view` | filter: status, pop, package, reseller, `due`, `expires_before/after`, tag |
| POST | `/customers` | `customers.create` | I; `customer.activation.requires_approval` হলে `pending` |
| GET | `/customers/{id}` | `customers.view` | |
| GET | `/customers/{id}/summary` | `customers.view` | ব্যালান্স, wallet, holds, পরের ঘটনা, `abilities` |
| PATCH | `/customers/{id}` | `customers.edit` | `If-Match` |
| GET/POST | `/customers/{id}/documents` | `customers.kyc.view` / `customers.edit` | আপলোড স্ক্যান; reveal লগ |
| POST | `/customers/{id}/kyc/approve` | `customers.kyc.approve` | |
| POST | `/customers/{id}/transfer` | `customers.transfer` | AP |
| POST | `/customers/{id}/archive` | `customers.archive` | AP |
| POST | `/customers/{id}/payment-numbers` | `customers.edit` | অতিরিক্ত পেমেন্ট নম্বর |
| POST | `/customers/export` | `customers.export` | A, S |
| POST | `/customers/import` | `customers.import` | A; dry-run আগে (migration API) |

### ৩.৩ সংযোগ ও সার্ভিস
| Method | Path | Permission | নোট |
|---|---|---|---|
| GET/POST | `/customers/{id}/connections` | `customers.view` / `connections.create` | I |
| GET/PATCH | `/connections/{id}` | `customers.view` / `connections.change_network` | |
| POST | `/connections/{id}/package-change` | `connections.change_package` | I, AP; `mode: immediate|next_cycle`; `preview=true` খরচ দেখায় |
| DELETE | `/scheduled-package-changes/{id}` | `connections.change_package` | |
| POST | `/connections/{id}/credentials/reset` | `customers.secret.reset` | I; নতুন পাসওয়ার্ড SMS |
| POST | `/connections/{id}/credentials/reveal` | `customers.secret.reveal` | S; কারণ বাধ্যতামূলক; ডিফল্ট বন্ধ |
| POST | `/connections/{id}/pause` / `/resume` | `service.pause` | I |
| POST | `/connections/{id}/terminate` | `service.terminate` | I, AP, S |
| POST | `/connections/{id}/reinstate` | `service.reinstate` | I, AP |
| GET | `/connections/{id}/holds` | `customers.view` | কারণ-chips, পরের ধাপের সময় |
| POST | `/connections/{id}/holds` | `service.hold.manual` | I; `reason_code`, `level`, `expires_at`, `note` |
| DELETE | `/connections/{id}/holds/{hold}` | `service.unblock` | I; সিস্টেম-hold মুছা যায় না |
| POST/DELETE | `/connections/{id}/promises[/{pid}]` | `service.promise` | I; সীমা `promise.max_*` |
| GET/POST/DELETE | `/connections/{id}/exemptions[/{eid}]` | `service.exempt` | I, AP; কারণ ও `expires_at` বাধ্যতামূলক |
| POST | `/billing/conversions` (`preview=true` সম্ভব) | `settings.billing` | I, AP; চলমান সংযোগের billing type/cycle রূপান্তর (10 ডক §২১) |
| POST | `/connections/{id}/sync` | `service.force_sync` | A-লঘু |
| GET | `/connections/{id}/sessions` / `/usage` / `/events` | `customers.view` | টাইমলাইন, ব্যবহার |
| GET | `/suspension/preview?date=` | `reports.operational` | কাল কারা সীমিত হবে |
| GET | `/suspension-runs`, `/suspension-runs/{id}` | `reports.operational` | |
| POST | `/suspension-runs/{id}/approve` / `/cancel` | `suspension.run.approve` | I, S |

### ৩.৪ প্যাকেজ
| Method | Path | Permission |
|---|---|---|
| GET/POST | `/packages` | `settings.billing` (লেখা) |
| GET/PATCH/DELETE | `/packages/{id}` | `settings.billing` |
| GET/POST | `/packages/{id}/prices` | `settings.billing` (effective-dated) |
| GET/PUT | `/resellers/{id}/package-rates` | `resellers.manage` |

### ৩.৫ বিলিং
| Method | Path | Permission | নোট |
|---|---|---|---|
| GET | `/invoices`, `/invoices/{id}` | `invoices.view` | |
| POST | `/billing/preview` | `invoices.view` | what-if: প্রস্তাবিত ইনভয়েস/proration গণনা, কোনো লেখা নয় |
| POST | `/invoices` | `invoices.adjust` | I; ম্যানুয়াল/adjustment |
| POST | `/invoices/{id}/void` | `invoices.void` | I, AP |
| POST | `/invoices/{id}/credit-notes` | `invoices.adjust` | I, AP |
| POST | `/invoices/{id}/write-off` | `writeoff.propose` / `.approve` | I, AP |
| GET | `/customers/{id}/statement` | `invoices.view` | লেজার-ভিত্তিক |
| POST | `/recharges` | `recharge.apply` | I; `connection_id`, `months`, wallet/পেমেন্টসহ |
| GET | `/recharges` | `invoices.view` | |
| POST | `/recharges/{id}/reverse` | `payments.reverse` | I, AP |
| GET/POST | `/discounts`, `/discounts/{id}/approve` | `discounts.apply` / `.approve` | I |
| POST | `/late-fees/{id}/waive` | `latefee.waive` | I |
| GET | `/billing/runs`, `/billing/runs/{id}` | `reports.operational` | জব ফলাফল |
| POST | `/billing/runs/{kind}/retry` | `settings.billing` | idempotent run_key |

### ৩.৬ পেমেন্ট
| Method | Path | Permission | নোট |
|---|---|---|---|
| POST | `/payments` | `payments.receive.*` | **I বাধ্যতামূলক**; `customer_id`, `amount_minor`, `method`, `channel`, `money_account_id`, `trx_id?`, `target_connection_id?`, `allocate_to?`, `deductions?[]` (kind `ait|vds`, amount_minor, certificate_no?; `payments.tax_deduction.record` লাগে); কাউন্টার নগদে খোলা teller session |
| GET | `/tax-deductions?status=awaiting_certificate` | `payments.tax_deduction.verify` | সার্টিফিকেট-অপেক্ষমাণ তালিকা |
| POST | `/tax-deductions/{id}/receive` / `/reject` | `payments.tax_deduction.verify` | I; reject = শুধু কর্তনের reversal (AR খোলে, লাইন কাটে না) |
| POST | `/teller/sessions`, `/teller/sessions/{id}/close` | `teller.session.open/close` | I; বন্ধে settlement জমা |
| GET | `/money-accounts`, `/money-accounts/{id}/health` | `payments.view` | নম্বর/ড্রয়ার/collector; ব্যালান্স-চেইন অবস্থা |
| GET | `/payments`, `/payments/{id}` | `payments.view` | |
| POST | `/payments/{id}/reverse` | `payments.reverse` | I, AP, S |
| POST | `/payments/{id}/refund` | `payments.refund` | I, AP, S |
| POST | `/payments/{id}/receipt/send` | `payments.view` | রসিদ SMS পুনঃপ্রেরণ |
| GET | `/payments/{id}/receipt` | `payments.view` | PDF/প্রিন্ট |
| GET | `/incoming-payments` | `unmatched.view` | filter: status, provider, age |
| POST | `/incoming-payments/{id}/match` | `unmatched.match` | I; `customer_id`, `learn_number?` |
| POST | `/incoming-payments/{id}/unmatch` | `unmatched.unmatch` | I |
| POST | `/incoming-payments/{id}/reject` | `unmatched.match` | I |
| POST | `/incoming-payments/{id}/resolve-conflict` | `unmatched.conflict.resolve` | I; ম্যানুয়াল এন্ট্রি বনাম আসা পেমেন্ট; এন্ট্রিকারী নিজে নয় |
| GET | `/payment-claims` | `claims.review` | |
| POST | `/payment-claims/{id}/approve` / `/reject` | `claims.review` | I |
| POST/GET | `/payment-intents`, `/payment-intents/{id}` | `payments.receive.digital_manual` | স্টাফ-প্রস্তুত পেমেন্ট লিংক |
| POST | `/reconciliation/statements` | `reconcile.import_statement` | A; ফাইল আপলোড |
| GET | `/reconciliation/runs`, `/runs/{id}` | `reconcile.import_statement` | চার শ্রেণি |
| GET | `/gateway-settlements` | `reports.financial` | |
| GET/POST/PATCH | `/gateway-accounts` | `gateways.configure` | S; secret write-only |
| POST | `/gateway-accounts/{id}/test` | `gateways.configure` | |
| GET/POST/DELETE | `/sms-forwarder/devices` | `sms_forwarder.manage` | নিবন্ধন-কোড তৈরি; বাতিল |

### ৩.৭ Wallet ও রিসেলার (ISP দিক)
| Method | Path | Permission | নোট |
|---|---|---|---|
| GET | `/customers/{id}/wallet` | `invoices.view` | লেজার-ভিত্তিক |
| POST | `/customers/{id}/wallet/adjust` | `wallet.adjust` | I, AP |
| GET/POST | `/resellers`, PATCH `/resellers/{id}` | `resellers.view` / `.manage` | I (POST), AP |
| GET | `/resellers/{id}/tree` | `resellers.view` | |
| GET | `/resellers/{id}/wallet` | `resellers.view` | লেজার ও ব্যালান্স |
| POST | `/resellers/{id}/topups` | `resellers.wallet.topup_approve` | I |
| POST | `/reseller-topups/{id}/approve` | `resellers.wallet.topup_approve` | I |
| POST | `/resellers/{id}/wallet/adjust` | `resellers.wallet.adjust` | I, AP |
| GET | `/resellers/{id}/commissions` | `resellers.view` | |
| POST | `/commissions/pay` | `resellers.commission.pay` | I |

### ৩.৮ নেটওয়ার্ক
| Method | Path | Permission | নোট |
|---|---|---|---|
| GET/POST | `/routers` | `routers.view` / `.manage` | credential রেসপন্সে আসে না |
| GET/PATCH | `/routers/{id}` | `routers.view` / `.manage` | |
| POST | `/routers/{id}/test-connection` | `routers.manage` | |
| POST | `/routers/{id}/tunnel` | `routers.manage` | S; VPN peer তৈরি/rotate, রাউটারে বসানোর RouterOS script ও minimal-privilege API user group ফেরত দেয় |
| POST | `/routers/{id}/credentials/rotate` | `routers.credentials.rotate` | S, I |
| GET | `/routers/{id}/health`, `/profiles` | `routers.view` | |
| POST | `/routers/{id}/sync-profiles` | `routers.manage` | A |
| GET/POST | `/olts`, GET `/onus`, `/onus/{id}` | `olt.view` / `.manage` | |
| GET | `/network-commands`, `/network-commands/{id}` | `commands.view` | |
| POST | `/network-commands/{id}/retry` / `/cancel` | `commands.retry` | I |
| GET | `/online-sessions` | `routers.view` | |
| POST | `/sessions/{id}/disconnect` | `service.force_sync` | I |
| GET | `/network/drift` | `commands.view` | |
| GET | `/network/external-changes` | `network.external_changes.view` | বাহ্যিক পরিবর্তন ও অচেনা secret (`reconcile_findings`) |
| GET | `/compliance/ip-lookup?ip=&port=&at=&reason=` | `compliance.ip_lookup` | S; `nat_log_mode` অনুযায়ী `cgnat_mappings` → `session_history`; `external_syslog`-এ public IP হলে জানায় যে ISP-র নিজের NAT log লাগবে; প্রতিটি অনুসন্ধান `compliance_lookups`-এ |
| POST | `/compliance/ip-lookup/export` | `compliance.ip_lookup.export` | S, A; আইন-প্রয়োগকারী অনুরোধের রেফারেন্স বাধ্যতামূলক |
| POST | `/network/reconcile` | `commands.retry` | A |
| GET/POST/PATCH | `/ip-pools`, `/branches`, `/zones`, `/pops` | `routers.manage` / `settings.*` | |
| GET/PUT | `/network/diagram` | `network.diagram.edit` | |
| POST | `/outages`, PATCH `/outages/{id}`, POST `/outages/{id}/notify` | `outage.declare` | I; বাল্ক SMS আলাদা অনুমতি |

### ৩.৯ সাপোর্ট, টাস্ক, ইনভেন্টরি
| Method | Path | Permission |
|---|---|---|
| GET/POST | `/tickets` | `tickets.view` / `.create` |
| GET/PATCH | `/tickets/{id}` | `tickets.view` |
| POST | `/tickets/{id}/messages`, `/assign`, `/close` | `tickets.create` / `.assign` / `.close` |
| GET/POST | `/tasks` | `tasks.assign` |
| POST | `/tasks/{id}/assign` | `tasks.assign` |
| GET/POST | `/inventory/items`, `/inventory/stock`, `/inventory/moves` | `inventory.*` |
| GET/POST | `/assets`, POST `/assets/{id}/assign` | `assets.assign` |

### ৩.১০ Collector ও Technician অ্যাপ
| Method | Path | Ability | নোট |
|---|---|---|---|
| GET | `/collector/route` | `collector:read` | আজকের রুট ও অ্যাসাইনড কাস্টমার (ন্যূনতম ডেটা) |
| GET | `/collector/customers` | `collector:read` | delta sync (`updated_since`) |
| POST | `/collector/sync` | `collector:write` | **ব্যাচ**: `client_batch_uuid` + payments[client_uuid], promises, tickets; আংশিক সফলতায় প্রতি-আইটেম ফল |
| GET/POST | `/collector/settlements` | `collector:write` | জমা দেওয়া |
| GET | `/collector/summary` | `collector:read` | আজকের আদায় ও নগদ হাতে |
| GET | `/technician/tasks` | `technician:read` | |
| POST | `/technician/tasks/{id}/start` / `/checkin` / `/complete` | `technician:write` | GPS, ছবি, ONU সিরিয়াল |
| POST | `/uploads` | লগইন | ছবি/ফাইল, ভাইরাস/টাইপ যাচাই |

### ৩.১১ অ্যাকাউন্টিং ও রিপোর্ট
| Method | Path | Permission | নোট |
|---|---|---|---|
| GET/POST | `/expenses`, POST `/expenses/{id}/approve` | `expenses.*` | I |
| GET | `/ledger/accounts`, `/ledger/journals` | `reports.financial` | কেবল-পঠন |
| GET | `/reports/{type}` | `reports.*` | `type`: income_expense, balance_sheet, collection, dues, expiring, arpu, churn, reseller, vat… |
| POST | `/reports/{type}/export` | `reports.*` | A, S (আর্থিক) |
| GET/POST | `/employees`, `/salary-sheets` | `hr.*` | |
| GET/PUT | `/targets` | `targets.set` | |
| POST | `/accounting/periods/lock` | `accounting.period_lock` | I, S |

### ৩.১২ SMS
| Method | Path | Permission | নোট |
|---|---|---|---|
| POST | `/sms/send` | `sms.send_single` | I, টেমপ্লেট/টেক্সট |
| POST | `/sms/bulk/preview` | `sms.send_bulk` | প্রাপক সংখ্যা ও খরচ দেখায় |
| POST | `/sms/bulk` | `sms.send_bulk` | I, A, AP; preview টোকেন বাধ্যতামূলক |
| GET | `/sms/messages` | `sms.logs.view` | |
| GET/POST/PATCH | `/sms/templates` | `sms.templates.edit` | |
| GET | `/sms/credit` | `sms.logs.view` | |
| POST | `/sms/credit/topup` | `sms.gateway.manage` | I |
| GET/PATCH | `/sms/gateways` | `sms.gateway.manage` | secret write-only |

### ৩.১৩ সেটিংস, ইউজার, অনুমোদন, অডিট
| Method | Path | Permission | নোট |
|---|---|---|---|
| GET | `/settings` | `settings.*` (পঠন) | catalog + কার্যকর মান ও উৎস-স্কোপ |
| GET | `/settings/{key}?scope=&scope_id=` | `settings.*` | ইতিহাস সহ |
| PUT | `/settings/{key}` | `settings.*` | I; `scope`, `value`, `effective_from`; ঝুঁকিপূর্ণে S |
| POST | `/settings/{key}/preview` | `settings.*` | প্রভাব-প্রিভিউ (কতজন বদলাবে) |
| DELETE | `/settings/{key}/values/{vid}` | `settings.*` | rollback |
| GET/POST | `/settings/presets` | `settings.*` | প্রিসেট প্রয়োগ |
| GET/POST | `/settings/export`, `/settings/import` | `settings.*` | A |
| CRUD | `/users`, `/users/{id}/scopes`, `/users/{id}/revoke-sessions` | `users.manage` | S (ঝুঁকিপূর্ণে) |
| CRUD | `/roles`, `/roles/{id}/permissions`, `/roles/{id}/limits` | `roles.manage` | S |
| GET | `/approvals`, `/approvals/{id}` | লগইন (প্রাসঙ্গিক) | নিজের অনুরোধ ও আমার অনুমোদনযোগ্য |
| POST | `/approvals/{id}/approve` / `/reject` | রোল+লিমিট অনুযায়ী | I; requester ≠ approver |
| GET | `/audit-logs` | `audit.view` | filter |
| POST | `/audit-logs/export` | `audit.export` | A, S |
| GET | `/access-review` | `users.manage` | কার কী অনুমতি |

### ৩.১৪ Migration (07 ডকের সাথে)
| Method | Path | Permission | নোট |
|---|---|---|---|
| POST | `/migrations` | `migration.run` | নতুন batch, সোর্স ধরন |
| POST | `/migrations/{id}/upload` | `migration.run` | A (parse) |
| GET/PUT | `/migrations/{id}/mapping` | `migration.run` | কলাম ও মান ম্যাপিং |
| POST | `/migrations/{id}/dry-run` | `migration.run` | A |
| GET | `/migrations/{id}/report`, `/errors.csv` | `migration.run` | |
| POST | `/migrations/{id}/commit` | `migration.run` | I, AP |
| POST | `/migrations/{id}/undo` | `migration.run` | I, AP |
| POST | `/routers/{id}/shadow` | `migration.run` | shadow mode চালু/বন্ধ |
| GET | `/migrations/parity` | `migration.run` | billing/profile parity |
| POST | `/cutover/waves/{id}/start` / `/rollback` | `migration.run` | I, AP (দ্বৈত অনুমোদন), S |

### ৩.১৫ ড্যাশবোর্ড ও সিস্টেম
| Method | Path | Permission |
|---|---|---|
| GET | `/dashboard/summary`, `/dashboard/collection-trend` | `reports.operational` |
| GET | `/dashboard/actions` ("আপনার করণীয়": unmatched, held ব্যাচ, sync failed, ingestion সতর্কতা) | লগইন (রোল অনুযায়ী) |
| GET | `/operations/{id}` | লগইন (নিজের) |
| GET | `/saas/subscription`, `/saas/invoices` | `saas.billing.view` |
| POST | `/saas/payments` | `saas.billing.view` (I) |
| GET | `/health` | নিরীক্ষণ (সীমিত তথ্য), `/health/deep` অভ্যন্তরীণ |

## ৪. Customer Portal API (`/api/v1/portal`)
| Method | Path | নোট |
|---|---|---|
| POST | `/auth/otp/request`, `/auth/otp/verify` | rate limit; অ্যাকাউন্ট আছে কি না প্রকাশ নয় |
| GET | `/me` | প্রোফাইল, সংযোগসমূহ, অবস্থা (full/restricted/disabled + কারণ) |
| PATCH | `/profile` | ঠিকানা/ইমেইল; ফোন বদলে OTP ×২ |
| GET | `/balance` | বকেয়া/wallet/মেয়াদ |
| GET | `/invoices`, `/receipts` (+PDF) | |
| POST | `/payments/intent` | I; purpose: `outstanding|invoice|recharge|wallet_topup`; ফেরত `redirect_url` |
| GET | `/payments/intent/{id}` | স্থিতি পোল ("যাচাই হচ্ছে") |
| POST | `/payment-claims` | I; "আমি পেমেন্ট করেছি" |
| POST | `/recharge` | I; wallet থেকে |
| POST | `/package-change` | I; `package_change.by_customer` |
| GET | `/usage` | `usage.collection_level` অনুযায়ী |
| GET/POST | `/tickets`, `/tickets/{id}/messages` | |
| GET | `/referrals` | চালু থাকলে |
| GET | `/connections/{id}/credentials` | `customer.portal.show_pppoe_password` + OTP step-up |
| GET | `/restricted/context?t=` | **walled garden পেজের জন্য।** কাস্টমার চেনার ক্রম (12 ডক §৮): (ক) রাউটার-রিডাইরেক্টের স্বাক্ষরিত স্বল্পমেয়াদি টোকেন `t` (router + username); (খ) উৎস-IP সরাসরি কাস্টমারের হলে সেশন থেকে; (গ) না পারলে `identify_required` ফেরত, পেজ কাস্টমার ID/ফোন + OTP চায়। **NAT-এর পেছনে উৎস-IP ISP-র পাবলিক IP, তাই শুধু IP-তে ভরসা নয়।** ফেরত শুধু নাম (আংশিক), পরিমাণ (ফিসহ), কারণ, পেমেন্ট বোতাম; পেমেন্ট চালু করতে OTP/যাচাই |

## ৫. Reseller API (`/api/v1/reseller`)
| Method | Path | নোট |
|---|---|---|
| GET | `/me`, `/wallet`, `/commissions`, `/reports/{type}` | নিজের সাব-ট্রি |
| GET/POST/PATCH | `/customers` | `reseller.can_create_customer`; স্কোপ সাব-ট্রি |
| POST | `/recharge` | I; wholesale wallet থেকে |
| POST | `/payments/cash` | I; নিজের কালেকশন রেকর্ড |
| POST | `/connections/{id}/suspend` / `/unsuspend` | `reseller.can_suspend`; ISP-র hold ভাঙা যায় না |
| POST | `/topups` | I; reference সহ |
| PUT | `/pricing` | `reseller.can_set_price`, min/max |
| GET/POST | `/subresellers` | `reseller.sub_reseller.enabled` |
| PUT | `/branding` | `reseller.branding.enabled` |
| POST | `/sms/send` | সীমিত |

## ৬. Central API (`/central/api/v1`)
| Method | Path | Permission |
|---|---|---|
| CRUD | `/tenants` | PO |
| POST | `/tenants/{id}/provision` / `/suspend` / `/terminate` | PO (A, I) |
| CRUD | `/plans`, `/subscriptions` | PO, PB |
| GET/POST | `/saas-invoices`, `/saas-payments` | PB |
| POST | `/sms-credits/topup`, GET `/sms-wallets` | PB |
| CRUD | `/feature-flags` | PO, PD |
| POST | `/impersonation/start` / `/stop` | PO, PS (শর্ত সহ) |
| GET | `/webhook-inbox`, POST `/webhook-inbox/{id}/retry` | PO, PD |
| CRUD | `/sms-parser-rules` | PO, PD |
| GET | `/provisioning-runs`, `/tenant-migrations` | PO, PD |
| GET | `/metrics/tenants` | PO |
| GET | `/audit-logs` | PO |

## ৭. Inbound endpoints
| Method | Path | প্রমাণীকরণ | আচরণ |
|---|---|---|---|
| POST | `/hooks/{provider}/{tenant_token}` | signature/টোকেন/IP | inbox → ২০০ → queue (11 ডক §৬) |
| GET | `/pay/callback/{provider}` | provider ফেরত | ব্রাউজার ফেরত; অবস্থা শুধু ইঙ্গিত, verify queue-তে |
| POST | `/ingest/sms` | ডিভাইস টোকেন + HMAC | idempotent (provider+trx_id) |
**কখনো:** এই এন্ডপয়েন্ট ক্লায়েন্ট-সরবরাহিত amount বিশ্বাস করে না।

## ৮. Event ব্যবস্থা
### ৮.১ Envelope
```json
{
  "id": "01J8...",              // ULID, ঘটনার অনন্য আইডি
  "name": "PaymentCompleted",
  "version": 1,
  "tenant_id": "01J...",
  "occurred_at": "2026-12-15T09:30:00Z",
  "actor": {"type": "user|system|customer|device", "id": "01J..."},
  "correlation_id": "01J...",   // পুরো অনুরোধ-শৃঙ্খল
  "causation_id": "01J...",     // কোন ঘটনা এটি ঘটাল
  "aggregate": {"type": "customer", "id": "01J...", "seq": 42},
  "payload": { }
}
```
### ৮.২ নিয়ম
1. **Transactional outbox:** ব্যবসায়িক লেখা ও `domain_events` সারি **একই DB transaction-এ**; commit-এর পরে dispatcher queue-তে। Redis ডাউন থাকলেও ঘটনা হারায় না (সারি `pending`, scheduler তুলে নেয়)।
2. **At-least-once:** consumer **অবশ্যই idempotent**: `processed_events(consumer, event_id)` unique বা স্বাভাবিক key (যেমন `svc:{conn}:{version}:{step}`)।
3. **ক্রম:** queue ক্রম নিশ্চিত করে না; তাই state_version/aggregate `seq` দিয়ে পুরোনো ঘটনা বাদ।
4. **নাম:** অতীত কাল (ঘটনা ঘটে গেছে), কমান্ড নয়। কমান্ড (`network_commands`) আলাদা।
5. **Payload:** ID ও পরিমাণ, বড় অবজেক্ট নয়; সংবেদনশীল ডেটা (পাসওয়ার্ড, NID, secret) কখনো নয়; ফোন মাস্ক।
6. **ভার্সন:** payload additive বদল; ভাঙলে `version` বাড়ে, পুরোনো consumer টিকিয়ে রাখা।
7. **Queue বিন্যাস:** `billing`, `payments`, `network-high` (reactivation), `network-normal`, `network-low` (reconcile), `sms`, `migration`, `reports`, `default`। প্রতি queue-তে আলাদা worker/limit। **Multi-tenant fairness:** প্রতি tenant-এ concurrency সীমা (একটি বড় tenant-এর বাল্ক কাজ অন্যদের আটকাবে না); `network-high`-এর আলাদা worker pool যা কখনো বাল্ক কাজে ব্যস্ত হয় না; SLO "পেমেন্ট থেকে লাইন চালু p95 < ২ মিনিট" মেট্রিক ও অ্যালার্টসহ (03 ডক)।
8. **Retry/DLQ:** exponential backoff; N বার ব্যর্থ → `failed_jobs`/dead + অ্যালার্ট; ম্যানুয়াল retry UI।
9. **Sync বনাম async:** আর্থিক ক্রিয়া (ledger) **transaction-এর ভেতরে**, বাকি পরিণতি (SMS, কমান্ড, বিশ্লেষণ) ইভেন্ট-চালিত পরে। wallet auto-apply, auto-recharge, wholesale কাটা, margin ও কমিশন accrual সবই আর্থিক, তাই মূল transaction-এ; **কোনো consumer journal লেখে না**। নিচের ক্যাটালগে consumer কলামে এগুলো নেই।
11. **Shadow মোড:** tenant `operating_mode = shadow` হলে SMS consumer `simulated` লেখে, network consumer `shadow_command_log`-এ, gateway intent তৈরি হয় না (07 ডক)।
10. **High-volume ঘটনা** (সেশন start/stop, usage) domain event নয়; আলাদা ingestion পাইপলাইন (batch upsert)।

### ৮.৩ Event ক্যাটালগ
কলাম: Event · কখন · মূল payload · মূল consumers

**Customer ও Connection**
| Event | কখন | Payload | Consumers |
|---|---|---|---|
| `CustomerCreated` | নতুন কাস্টমার | customer_id, reseller_id, pop_id | Welcome SMS, রিসেলার কাউন্টার, বিশ্লেষণ |
| `CustomerUpdated` | প্রোফাইল বদল | customer_id, changed_fields | ক্যাশ invalidate, অডিট |
| `CustomerKycApproved` | KYC অনুমোদিত | customer_id | `kyc_pending` hold মুক্ত |
| `CustomerTransferred` | এলাকা/রিসেলার বদল | customer_id, from/to | wallet/margin পুনঃমূল্যায়ন, কালেক্টর রুট |
| `CustomerArchived` | আর্কাইভ | customer_id | সার্চ ইন্ডেক্স |
| `ConnectionCreated` / `ConnectionActivated` | সংযোগ তৈরি/চালু | connection_id, package_id, router_id | কমান্ড (secret তৈরি), প্রথম ইনভয়েস/রিচার্জ |
| `PackageChangeScheduled` / `PackageChangeApplied` | বদল নির্ধারিত/প্রয়োগ | connection_id, from, to, mode, effective_on | কমান্ড (profile), SMS, ইনভয়েস |
| `ConnectionPaused` / `ConnectionResumed` | বিরতি | connection_id, until | hold, মেয়াদ সমন্বয় |
| `ConnectionTerminated` / `ConnectionReinstated` | বাতিল/পুনরুদ্ধার | connection_id | কমান্ড, ONU/IP মুক্ত, ইনভেন্টরি টাস্ক |
| `CredentialsReset` | পাসওয়ার্ড রিসেট | connection_id | কমান্ড, SMS |

**Billing**
| Event | কখন | Payload | Consumers |
|---|---|---|---|
| `InvoiceIssued` | ইনভয়েস ইস্যু (wallet auto-apply ও wholesale কাটা একই transaction-এ হয়ে গেছে) | invoice_id, customer_id, total_minor, due_date, wallet_applied_minor | SMS, রিপোর্ট |
| `RevenueRecognized` | অগ্রিম আয় period শুরুতে স্বীকৃত | ref (invoice/recharge), month, amount | রিপোর্ট |
| `BillingConverted` | চলমান সংযোগের type/cycle রূপান্তর | connection_id, from, to, effective_on | SMS (ঐচ্ছিক), অডিট |
| `InvoiceVoided` / `InvoiceAdjusted` | বাতিল/সমন্বয় | invoice_id, delta_minor | `reevaluate` (suspension), SMS |
| `InvoiceOverdue` | দৈনিক জব, due+grace পার | invoice_id, overdue_minor | `billing_overdue` hold |
| `RechargeApplied` | রিচার্জ | connection_id, period_end, total_minor | `reevaluate`, রসিদ SMS, রিসেলার, কালেকশন |
| `RechargeReversed` | রিচার্জ উল্টানো | recharge_id | মেয়াদ rollback নীতি, `reevaluate` |
| `RechargeExpiring` | মেয়াদ শেষের -৩/-১/০ দিন | connection_id, expires_on | reminder SMS |
| `RechargeExpired` | মেয়াদ শেষ + grace | connection_id | `validity_expired` hold |
| `LateFeeApplied` | জরিমানা | invoice_id, amount | SMS (ঐচ্ছিক) |
| `DiscountApplied` / `DiscountApproved` | ছাড় | discount_id, amount | অডিট, রিপোর্ট |
| `BillingRunCompleted` / `BillingRunFailed` | জব শেষ/ব্যর্থ | run_key, stats | অ্যাডমিন অ্যালার্ট |

**Payment**
| Event | কখন | Payload | Consumers |
|---|---|---|---|
| `PaymentIntentCreated` / `…Succeeded` / `…Failed` / `…Expired` | অনলাইন চেকআউট | intent_id, provider, amount | পোর্টাল স্থিতি, রিকনসাইল পোলার |
| `IncomingPaymentReceived` | gateway/SMS/statement | incoming_id, provider, trx_id, amount | MatchingEngine, claim মিলান |
| `IncomingPaymentMatched` | অটো/ম্যানুয়াল ম্যাচ | incoming_id, customer_id, confidence, mode | `PaymentService::receive` |
| `UnmatchedPaymentAged` | unmatched > সীমা | incoming_id, age | অ্যাডমিন অ্যালার্ট, suspension skip তালিকা |
| `PaymentClaimSubmitted` / `…Matched` / `…Expired` | কাস্টমার দাবি | claim_id, trx_id | স্টাফ কিউ, SMS |
| **`PaymentCompleted`** | পেমেন্ট গৃহীত ও প্রয়োগ (allocation, রিচার্জ, margin/কমিশন, reevaluate একই transaction-এ সম্পন্ন) | payment_id, customer_id, amount_minor, channel, money_account_id, allocations[], recharges[] | রসিদ SMS (transactional, quiet hours-মুক্ত), কালেক্টর সংখ্যা, ড্যাশবোর্ড realtime, রিপোর্ট |
| `PaymentLinkConflict` | ম্যানুয়াল TrxID বনাম আসা পেমেন্ট অমিল | incoming_id, payment_id | বিরোধ কিউ, অ্যালার্ট |
| `BalanceChainBroken` | নম্বরের SMS ব্যালান্স-চেইন ভাঙা | money_account_id, expected, actual | ঐ নম্বরে auto-apply স্থগিত, owner অ্যালার্ট, ingestion gate |
| `TellerSessionClosed` | কাউন্টার ক্যাশ সেশন বন্ধ | session_id, expected, submitted | settlement অনুমোদন কিউ |
| `PaymentReversed` | reversal | payment_id | ইনভয়েস পুনঃখোলা, রিচার্জ নীতি, অডিট |
| `RefundIssued` | refund | payment_id, amount | wallet/লেজার, SMS |
| `PaymentFlagged` / `PaymentVerified` | অযাচাইকৃত/যাচাই | payment_id, source | রিপোর্ট, সন্দেহজনক কিউ |
| `ReconciliationCompleted` / `ReconciliationMismatchFound` | স্টেটমেন্ট মিলান | run_id, counts | অ্যাডমিন অ্যালার্ট |
| `GatewayWebhookDead` | webhook ব্যর্থ ৩য়/শেষ | inbox_id, provider | সুপার-অ্যাডমিন অ্যালার্ট |

**Wallet, Reseller, Settlement**
| Event | কখন | Payload | Consumers |
|---|---|---|---|
| `WalletCredited` / `WalletDebited` | wallet নড়াচড়া | owner, amount, ref | SMS, রিপোর্ট (auto-recharge পেমেন্টের transaction-এই) |
| `ResellerTopupRequested` / `ResellerTopupApproved` | top-up | reseller_id, amount | অনুমোদন কিউ, wallet |
| `WholesaleDeducted` | wholesale কাটা | reseller_id, connection_id, amount | রিপোর্ট |
| `ResellerFundsLow` / `ResellerFundsRestored` | সীমা পার/ফেরা | reseller_id, balance | `reseller_funds` hold নীতি, SMS |
| `CommissionAccrued` / `CommissionPaid` | কমিশন (পোস্টিং মূল transaction-এ) | reseller_id, amount | রিসেলার নোটিফিকেশন, রিপোর্ট |
| `SettlementSubmitted` / `…Approved` / `…Disputed` | collector settlement | settlement_id, difference | লেজার, অনুমোদন কিউ |

**Service (Suspension)**
| Event | কখন | Payload | Consumers |
|---|---|---|---|
| `HoldAdded` / `HoldRemoved` | hold বদল | connection_id, reason, level | `reevaluate` |
| `ServiceLevelChanged` | স্তর বদল | connection_id, from, to, state_version | NetworkCommand তৈরি, SMS, অডিট, UI realtime |
| `SuspensionRunHeld` / `…Approved` / `…Completed` | রান অবস্থা | run_id, counts | অ্যাডমিন বিজ্ঞপ্তি |
| `PromiseCreated` / `PromiseExpired` | promise | connection_id, until | `reevaluate` |
| `ReactivationFailed` | চালু করা ব্যর্থ | connection_id, error | **উচ্চ অগ্রাধিকার অ্যালার্ট** |
| `DriftDetected` / `ExternalChangeDetected` / `ExternalChangeReverted` | রাউটার অমিল (আমাদের drift বনাম বাহ্যিক হাতে-করা পরিবর্তন) | connection_id, desired, actual, kind | reconcile নীতি, owner রিপোর্ট |
| `UnknownSecretDetected` | রাউটারে DB-তে নেই এমন secret/সেশন | router_id, username | owner রিপোর্ট |
| `IngestionGateEscalated` | gate ৪৮ ঘণ্টা পেরোল | money_account_id | owner সিদ্ধান্ত কিউ |
| `TerminateCandidateListed` | ৬০ দিন পর | connection_id | অ্যাডমিন তালিকা |

**Network**
| Event | কখন | Payload | Consumers |
|---|---|---|---|
| `RouterWentDown` / `RouterRecovered` | health চেক | router_id | অ্যালার্ট, retry পুনরায়, outage ডিটেক্টর |
| `RouterTunnelDown` / `RouterTunnelUp` | VPN tunnel অবস্থা | router_id, tunnel_uuid | অ্যালার্ট; ডাউন থাকলে ঐ রাউটারে নতুন suspend নেই (fail-open) |
| `NetworkCommandQueued` / `…Succeeded` / `…Failed` / `…Dead` / `…Superseded` | কমান্ড জীবনচক্র | command_id, connection_id | `sync_status`, অ্যালার্ট |
| `OnuOffline` / `OnuRecovered` / `OnuWeakSignal` | OLT poll | onu_id, rx_dbm | ticket স্বয়ংক্রিয় (ঐচ্ছিক), ড্যাশবোর্ড |
| `MassOutageDetected` / `MassOutageResolved` | `network.outage.threshold` | pop/router, affected | `pause_during_outage`, outage SMS, service credit |

**Support, SMS**
| Event | কখন | Payload | Consumers |
|---|---|---|---|
| `TicketOpened` / `TicketAssigned` / `TicketResolved` / `TicketSlaBreached` | ticket | ticket_id | SMS, অ্যাডমিন অ্যালার্ট |
| `TaskAssigned` / `TaskCompleted` | টাস্ক | task_id | অ্যাপ push, ইনভেন্টরি/সংযোগ |
| `SmsQueued` / `SmsSent` / `SmsDelivered` / `SmsFailed` | SMS | sms_id | ক্রেডিট ledger, fallback gateway |
| `SmsCreditLow` | ক্রেডিট কম | tenant, balance | অ্যাডমিন সতর্কতা, রিচার্জ প্রস্তাব |

**Platform / SaaS**
| Event | কখন | Consumers |
|---|---|---|
| `TenantProvisioned` / `TenantProvisionFailed` | প্রভিশনিং | স্বাগত ইমেইল/SMS, অ্যালার্ট |
| `SubscriptionPastDue` / `TenantReadOnlyEntered` / `TenantReadOnlyExited` | সাবস্ক্রিপশন | tenant owner বিজ্ঞপ্তি, **end-customer অপরিবর্তিত** |
| `SaasInvoiceIssued` / `SaasInvoicePaid` | SaaS বিল | রসিদ |
| `TenantMigrationFailed` | schema migration ব্যর্থ | DevOps অ্যালার্ট |

**Security ও Audit**
| Event | কখন | Consumers |
|---|---|---|
| `ApprovalRequested` / `Approved` / `Rejected` / `Expired` | maker-checker | approver নোটিফিকেশন, কার্যকর করা |
| `SecretRevealed` / `SensitiveDataViewed` | step-up reveal | `data_access_logs`, owner বিজ্ঞপ্তি (ঐচ্ছিক) |
| `DataExported` | এক্সপোর্ট | অডিট, owner বিজ্ঞপ্তি |
| `ImpersonationStarted` / `Ended` | platform সাপোর্ট | tenant audit-এ দৃশ্যমান |
| `RoleChanged` / `UserLocked` / `DeviceRegistered` / `DeviceRevoked` | অ্যাক্সেস | অডিট, অ্যালার্ট |
| `LoginFailedBurst` / `PermissionDeniedBurst` | অস্বাভাবিক | সুরক্ষা অ্যালার্ট |

**Migration**
| Event | কখন | Consumers |
|---|---|---|
| `MigrationDryRunCompleted` / `MigrationCommitted` | import | রিপোর্ট, SMS (ঐচ্ছিক) |
| `ShadowParityReportReady` | parity | অ্যাডমিন |
| `CutoverWaveStarted` / `CutoverWaveCompleted` / `RollbackExecuted` | cutover | অ্যালার্ট, `write_owner` বদল |

### ৮.৪ মূল পরিণতি-শৃঙ্খল (উদাহরণ)
**পেমেন্ট → লাইন চালু:**
```
IncomingPaymentReceived -> (ব্যালান্স-চেইন যাচাই) -> MatchingEngine -> IncomingPaymentMatched
  -> PaymentService::receive — এক transaction:
       payment, allocation, (recharge মডেলে) রিচার্জ, margin/কমিশন, সব journal,
       reevaluate -> hold মুক্ত -> state_version N+1 -> network_commands + SMS outbox সারি
  -> [commit] dispatch:
       NetworkCommandQueued (network-high) -> Succeeded -> SmsQueued (reactivated)
  -> [commit] ইভেন্ট: PaymentCompleted, RechargeApplied, HoldRemoved, ServiceLevelChanged
       -> SmsQueued (রসিদ), ড্যাশবোর্ড realtime, কালেক্টর সংখ্যা, রিপোর্ট
```
আর্থিক কিছুই commit-এর পরে ঘটে না; consumer ব্যর্থ হলে শুধু SMS/ড্যাশবোর্ড দেরি হয়, টাকা বা লাইন নয়।
**রাতের জব → লাইন সীমিত:** `RechargeExpired` → `HoldAdded(validity_expired)` → `ServiceLevelChanged` → `NetworkCommandQueued` → (সফল) `SmsQueued` (গার্ড-সহ, 12 ডক §৬)।

## ৯. Realtime (Reverb) চ্যানেল
| চ্যানেল | ঘটনা | অনুমোদন |
|---|---|---|
| `private-tenant.{id}.dashboard` | কালেকশন কাউন্টার, অনলাইন সংখ্যা, "আপনার করণীয়" বদল | `reports.operational` |
| `private-tenant.{id}.alerts` | `MassOutageDetected`, `ReactivationFailed`, `RouterWentDown`, ingestion সতর্কতা | রোল অনুযায়ী (NW/OW/MG) |
| `private-customer.{uuid}.timeline` | `ServiceLevelChanged`, `PaymentCompleted`, `SmsSent` | `customers.view` + স্কোপ |
| `private-user.{id}.approvals` | `ApprovalRequested/Approved` | নিজের |
| `private-operation.{id}` | অ্যাসিঙ্ক অপারেশনের অগ্রগতি | অপারেশনের মালিক |
| `private-portal.{customer}` | পেমেন্ট ইনটেন্ট স্থিতি | সেই কাস্টমার |
- payload ন্যূনতম (আইডি + কী বদলাল); বিস্তারিত API থেকে।
- স্কোপ বদলালে সাবস্ক্রিপশন পুনঃযাচাই; সংযোগ বিচ্ছিন্ন হলে পোল-ফলব্যাক।

## ১০. Outbound Webhooks (পরের ধাপ)
ISP নিজের সিস্টেমে (যেমন নিজস্ব CRM/ERP) ঘটনা পেতে চাইলে:
- `webhook_endpoints` (url, secret 🔒, subscribed_events, status), `webhook_deliveries` (event_id, attempt, status, response_code)।
- টপিক সীমিত: `payment.completed`, `invoice.issued`, `customer.created`, `connection.service_level_changed`, `recharge.applied`।
- স্বাক্ষর `X-Signature: t=...,v1=HMAC`; retry (১ মি → ২৪ ঘণ্টা); ৫০০ ধারাবাহিক ব্যর্থতায় endpoint স্বয়ংক্রিয় বন্ধ ও বিজ্ঞপ্তি।
- payload ন্যূনতম, secret/NID ছাড়া।
- Public API token (ISP-র নিজস্ব ইন্টিগ্রেশনের জন্য) আলাদা scope (read-only প্রথমে)।

## ১১. ডেটা মডেল সংযোজন (08 ডকে যোগ হয়েছে)
`domain_events` (outbox: id, name, version, aggregate_type/id/seq, payload, correlation_id, causation_id, status, available_at, dispatched_at), `processed_events` (consumer, event_id unique), `idempotency_keys` (scope, key, request_hash, response, status, expires_at), `operations` (অ্যাসিঙ্ক), পরে `webhook_endpoints/deliveries`, Sanctum `personal_access_tokens` (abilities, device)।

## ১২. কনফিগারেশন (নতুন)
`api.idempotency.ttl_hours` (১৬৮), `api.rate_limits.*` (সারফেস অনুযায়ী), `api.min_app_version.collector/technician`, `realtime.enabled`, `webhook.outbound.enabled`, `events.retention_days` (processed_events ও dispatched outbox পরিষ্কার)।

## ১৩. টেস্ট
| গ্রুপ | কেস |
|---|---|
| Contract | OpenAPI স্পেক বনাম আসল রেসপন্স; ভাঙা পরিবর্তন CI-তে ধরা (spec diff) |
| Idempotency | একই key পুনঃপ্রেরণ; ভিন্ন body; সমান্তরাল দুই অনুরোধ; মেয়াদ শেষ |
| Permission | প্রতি এন্ডপয়েন্ট × রোল ম্যাট্রিক্স (13 ডক ডেটা ফাইল থেকে স্বয়ংক্রিয়); AP ও S পথ (`202`/`401`) |
| Scope/IDOR | অন্য স্কোপ/tenant-এর ID → ৪০৪ |
| Pagination/filter | cursor স্থায়িত্ব, বড় ডেটা |
| Error | প্রতিটি ডোমেইন কোড একবার ঘটানো, ফরম্যাট RFC 7807 |
| Event contract | প্রতি event-এর JSON schema; producer ও consumer টেস্ট; payload-এ সংবেদনশীল ফিল্ড অনুপস্থিত |
| Outbox | commit-এর আগে ক্র্যাশ → কোনো ঘটনা নয়; commit-এর পরে ক্র্যাশ → dispatcher তোলে |
| Consumer idempotency | একই ঘটনা ১০ বার → ফল এক |
| Ordering | পুরোনো `state_version` ঘটনা বাদ |
| Realtime | চ্যানেল অনুমোদন, scope বদলে সাবস্ক্রিপশন |
| Collector sync | অফলাইনে ৫০টি পেমেন্ট, আংশিক সফলতা, পুনঃপ্রেরণ; মাস lock হওয়ার পরে sync (business_date = sync-এর দিন) |
| Read-only/shadow | read-only-তে টাকা-প্রবেশ এন্ডপয়েন্ট চলে; shadow-এ SMS `simulated`, intent তৈরি `tenant.shadow_mode` |
| আর্থিক consumer নেই | কোনো event consumer journal লেখে না (স্থির বিশ্লেষণ/আর্কিটেকচার টেস্ট) |
| Fairness | বড় tenant-এর বাল্ক কাজ চলাকালীন অন্য tenant-এর reactivation p95 < ২ মিনিট |
| Rate limit | সীমা, লক, `Retry-After` |
| Load | ১০,০০০ কাস্টমার তালিকা/সার্চ লেটেন্সি; ঘটনার ব্যাকলগ নিষ্কাশন সময় |

## ১৪. বাস্তবায়ন ক্রম
1. কাঠামো: Route/FormRequest/Service/Resource টেমপ্লেট, error handler (RFC 7807), `Idempotency` middleware, OpenAPI জেনারেশন।
2. Outbox + dispatcher + `processed_events` + event catalog (enum/schema)।
3. Auth, `/me`, permission middleware (13 ডক)।
4. Customers, Connections, Packages।
5. Billing, Payments, Incoming/Claims (Phase 4)।
6. Network commands, holds, suspension runs (Phase 3/5)।
7. Collector sync ও অ্যাপ endpoints (Phase 6)।
8. Reports, SMS, Settings, Approvals।
9. Reseller API (Phase 6), Portal API (Phase 7a; walled-garden `restricted/context` Phase 5)।
10. Realtime, Central API (Phase 7a), Outbound webhooks (Phase 8)।

## ১৫. খোলা প্রশ্ন
1. ~~Admin UI: Inertia/Livewire নাকি পূর্ণ SPA?~~ **নির্ধারিত:** Inertia + Vue 3 ([ADR-0001](adr/0001-admin-ui-inertia-vue.md))। Admin page-এর জন্য JSON API লাগে না; অ্যাপ, পোর্টাল ও রিসেলারের জন্য এই API তবু দরকার।
2. Public API/outbound webhook কবে (MVP-তে নয়, প্রস্তাব Phase 8)?
3. Event store কি শুধু outbox (কিছুদিন পর পরিষ্কার) নাকি দীর্ঘমেয়াদি ইতিহাসও রাখব (বিশ্লেষণের জন্য)?
4. GraphQL দরকার নেই (REST যথেষ্ট) এটা নিশ্চিত?
5. মোবাইল অ্যাপ প্রযুক্তি (Flutter বনাম PWA) ও পুশ নোটিফিকেশন সরবরাহকারী।
