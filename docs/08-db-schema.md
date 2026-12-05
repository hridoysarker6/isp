# DB Schema ডিজাইন (MySQL 8)

দুই স্তর: **Central DB** (সব tenant-এর জন্য এক) আর **Tenant DB** (প্রতি ISP-র আলাদা)।
সম্পর্কিত: [03-architecture.md](03-architecture.md), [07-migration-design.md](07-migration-design.md)

## ০. সাধারণ নিয়ম
| বিষয় | সিদ্ধান্ত |
|---|---|
| Engine/Charset | InnoDB, `utf8mb4`, collation `utf8mb4_0900_ai_ci` (বাংলা সহ) |
| PK | `BIGINT UNSIGNED AUTO_INCREMENT` (ভেতরে), বাইরে দেখানো রেকর্ডে `uuid` (ULID, unique) |
| টাকা | **`BIGINT` minor unit (পয়সা)**, কলামের নাম `*_minor`। float নিষিদ্ধ। মুদ্রা BDT ধরা (`currency CHAR(3)` রাখা হবে ভবিষ্যতের জন্য শুধু central ও gateway টেবিলে) |
| সময় | **`DATETIME` (UTC)**; MySQL `TIMESTAMP` নয় (২০৩৮ সীমা ও session-টাইমজোন রূপান্তর এড়াতে)। টাইমজোন রূপান্তর অ্যাপ-স্তরে। ব্যবসায়িক তারিখ (due_date, period) `DATE`, **Asia/Dhaka** অনুযায়ী গণনা |
| Soft delete | শুধু customer, package, router, user। আর্থিক টেবিল **কখনো মুছবে না** (reversal দিয়ে) |
| অডিট | `created_by`, `updated_by` (nullable) + `audit_logs` |
| Enum | `VARCHAR` + CHECK/অ্যাপ enum (migration সহজ রাখতে MySQL ENUM নয়) |
| Idempotency | নির্দিষ্ট `*_key` কলামে UNIQUE (নিচে চিহ্নিত 🔑) |
| Encryption | 🔒 = Laravel encrypted cast (অ্যাপ-স্তরে) |
| FK | ট্রানজ্যাকশনাল টেবিলে FK রাখব; টাইম-সিরিজ ও লগে FK নয় (পারফরম্যান্স) |

---

## ১. CENTRAL DB

### ১.১ Tenant ও ডোমেইন
**tenants**
| কলাম | টাইপ | নোট |
|---|---|---|
| id, uuid | | |
| name | varchar(150) | ISP নাম |
| slug | varchar(60) unique | subdomain |
| status | varchar(20) | `provisioning, trial, active, readonly, suspended, terminated` |
| db_host, db_name, db_user 🔒, db_password 🔒 | | tenant DB সংযোগ |
| active_data_key_version | int | **envelope encryption:** tenant-এর বর্তমান data key-র সংস্করণ (`tenant_data_keys`)। tenant DB-র 🔒 ক্ষেত্র এই key-তে এনক্রিপ্টেড; এক key ফাঁস মানে সব tenant নয় |
| operating_mode | varchar(20) | `shadow | live`। `shadow` হলে কোনো বাহ্যিক side-effect নেই (SMS, gateway, router; 07 ডক §৯) |
| plan_id | FK saas_plans | |
| owner_name, owner_phone, owner_email | | |
| locale, timezone | | default `bn`, `Asia/Dhaka` |
| settings | json | white-label, বিলিং ডিফল্ট |
| trial_ends_at, activated_at, terminated_at | | |
| schema_version | varchar(30) | সর্বশেষ tenant migration |

**tenant_domains**: tenant_id, domain (unique), type (`subdomain|custom`), verified_at, is_primary।

**tenant_data_keys** (envelope encryption, ADR-0002 #১২): tenant_id, version, key_wrapped (master key দিয়ে মোড়ানো; master key KMS/আলাদা সার্ভারে), master_key_id, status (`active|retiring|retired`), created_at, retired_at; 🔑 `tenant_id+version` unique। প্রতিটি ciphertext-এ key version থাকে, তাই rotation-এর সময় পুরোনো ডেটা পুরোনো key-তে পড়া যায় আর পটভূমিতে নতুন key-তে re-encrypt হয়; সব re-encrypt শেষ হলে পুরোনো key `retired`।

**tenant_provisioning_runs**: tenant_id, step, status, error, started_at, finished_at (🔑 `tenant_id+step` unique, পুনরায় চালানো নিরাপদ)।

**tenant_migration_runs**: tenant_id, batch, status, error, ran_at (সব tenant DB-তে migration ট্র্যাক)।

**router_tunnels** (রাউটার সংযোগ, 03 ডক "Router connectivity"): tenant_id, router_uuid, kind (`wireguard|sstp|ovpn|public_api`), peer_public_key, tunnel_ip (🔑 unique, platform-ব্যাপী address plan, যাতে ISP-দের প্রাইভেট সাবনেট overlap না করে), allowed_ips, status (`pending|up|down`), last_handshake_at, rotated_at। Central-এ, কারণ address plan সব tenant জুড়ে এক।

### ১.২ SaaS সাবস্ক্রিপশন
**saas_plans**: code (unique), name, price_minor, billing_period (`monthly|yearly`), included_customers, extra_customer_price_minor, limits json (routers, staff, sms), features json, is_active।

**saas_subscriptions**: tenant_id, plan_id, status (`trialing|active|past_due|readonly|canceled`), current_period_start/end (DATE), grace_until, readonly_since, canceled_at।

**saas_invoices**: tenant_id, invoice_no (unique), period_start/end, items json, subtotal_minor, vat_minor, total_minor, status, due_date, issued_at, paid_at, 🔑 `tenant_id+period_start` unique।

**saas_payments**: tenant_id, saas_invoice_id, amount_minor, method, gateway, trx_id, status, 🔑 `gateway+trx_id` unique।

**saas_usage_snapshots**: tenant_id, snap_date, active_customers, total_customers, sms_sent, routers (unique `tenant_id+snap_date`)। বিল গণনার ভিত্তি।

### ১.৩ SMS ক্রেডিট (কেন্দ্রীয়, কারণ আমরা রিসেল করব)
**sms_wallets**: tenant_id unique, balance_credits (cached)।
**sms_credit_ledger**: tenant_id, type (`topup|reserve|settle|release|refund|adjust`), credits (±), amount_minor, ref_type, ref_id, 🔑 idempotency_key unique (`{tenant}:{sms_id}:{type}`), balance_after।
> Central ক্রেডিট ও tenant `sms_messages` দুই আলাদা DB, তাই এক transaction সম্ভব নয়। প্যাটার্ন: পাঠানোর আগে **reserve** → gateway ফল অনুযায়ী **settle** (ব্যবহৃত segment) বা **release**। রাতের reconcile: tenant-এর পাঠানো segment-যোগফল = central settle-যোগফল; অমিলে অ্যালার্ট।

### ১.৪ Webhook ইনবক্স (কোন tenant-এর পেমেন্ট তা আগে জানা নেই)
**gateway_webhook_inbox**: provider (`bkash|nagad|sslcommerz|…`), event_id/trx_id, 🔑 `provider+event_id` unique, tenant_id (nullable), payload json, signature_valid bool, status (`received|routed|processed|failed|ignored`), attempts, received_at, processed_at।

### ১.৫ সুপার অ্যাডমিন ও সাপোর্ট
**super_admins** (name, email, password, 2fa), **impersonation_logs** (super_admin_id, tenant_id, tenant_user_id, reason, started_at, ended_at, ip), **feature_flags** (key, tenant_id nullable, enabled), **central_audit_logs**।

---

## ২. TENANT DB

### ২.১. সংগঠন, ইউজার, অনুমতি
| টেবিল | মূল কলাম |
|---|---|
| **branches** | name, code, address, is_active |
| **zones** | branch_id, name, code |
| **pops** | zone_id, name, lat, lng, address, notes |
| **users** | name, email unique?, phone unique, password, status, type (`admin|staff|operator|collector|technician`), last_login_at, 2fa 🔒 |
| **roles** / **permissions** / **role_permissions** / **user_roles** | granular (`customers.view`, `payments.collect`, `customers.suspend`…) |
| **user_scopes** | user_id, role_id, scope_type (`branch|zone|pop|reseller|own|assigned`), scope_id | ডেটা সীমিত রাখতে (প্রতি (রোল, স্কোপ) জোড়ে) |
| **role_limits** | role_id, key, value, unit | ছাড়/refund/promise ইত্যাদির সীমা (13-permission-matrix.md §৫) |
| **approval_requests** | uuid, action_type, subject_type/id, payload_hash, payload json, amount_minor, requester_id, approver_id, status (`pending|approved|rejected|expired|executed`), reason, expires_at, executed_at | maker-checker |
| **data_access_logs** | user_id, subject_type/id, field (`kyc|secret|phone`), reason, ip, at | সংবেদনশীল তথ্য দেখার লগ |
| **user_devices** | user_id, device_id, label, status, last_seen_at, revoked_at | মোবাইল অ্যাপ ডিভাইস বাঁধা |
| permissions/roles বাড়তি কলাম | `permissions`: module, feature_key, is_sensitive, requires_step_up, requires_approval_default; `roles`: is_system, parent_template; `users`: status, last_active_at, must_change_password; `audit_logs`: result, approval_id, via |
| **setting_definitions** | key unique, group, type, default json, scopes_allowed, validation, is_sensitive (বিস্তারিত: 09-configuration.md) |
| **setting_values** | key, scope_type (শ্রেণিবদ্ধ: `connection|customer|package|reseller|pop|zone|branch|tenant`; পার্শ্ব-স্কোপ: `router|role|user`), scope_id, value json, effective_from (DATE), created_by। 🔑 `key+scope_type+scope_id+effective_from` unique। সবচেয়ে নির্দিষ্ট স্কোপ জেতে (অগ্রাধিকার 09 ডক §১); `platform` ডিফল্ট `setting_definitions.default`-এ |
| **number_sequences** | name (`customer`,`invoice`,`receipt`), prefix, next_value, reset_policy | 🔑 লকিং দিয়ে |
| **audit_logs** | user_id, action, entity_type, entity_id, old json, new json, ip, ua, created_at (ইনডেক্স entity, user, date; মাসিক partition) |

### ২.২. প্যাকেজ
**packages**: name, code unique, type (`pppoe|hotspot|static|corporate`), speed_down_kbps, speed_up_kbps, price_minor, validity_days (nullable), billing_type_default, vat_applicable bool, router_profile_hint, fup json, night_schedule json, bdix_speed_kbps, is_active, deleted_at।
**package_prices** (তারিখ-ভিত্তিক দাম): package_id, price_minor, effective_from (DATE), effective_to। দাম বদলালে পুরোনো ইনভয়েস অপরিবর্তিত।
**reseller_package_rates**: reseller_id, package_id, wholesale_price_minor, sell_price_min/max।

### ২.৩. কাস্টমার
**customers**
| কলাম | টাইপ | নোট |
|---|---|---|
| id, uuid | | |
| code | varchar(30) unique | দৃশ্যমান Customer ID (`number_sequences`) |
| name, father_name? | | |
| phone, phone_alt | varchar(15) | সার্চ ইনডেক্স (`01XXXXXXXXX`) |
| email, nid_no 🔒, dob, gender | | |
| customer_type, vat_bin | varchar(20), varchar(20) null | `individual|corporate`; কর্পোরেট ক্রেতার BIN চালানে (Mushak-6.3) ছাপা হয়, আর কর্পোরেটে উৎসে কর কর্তন (`payment_tax_deductions`) প্রত্যাশিত |
| address, area, lat, lng | | |
| branch_id, zone_id, pop_id | FK | |
| reseller_id | FK null | সরাসরি হলে null |
| billing_mode | varchar(20) | `per_connection|consolidated`; তৈরির সময় কার্যকর setting থেকে বসানো (materialized), **এই কলামই সত্য**। বদল শুধু স্পষ্ট অপারেশনে, পরের সাইকেল থেকে |
| status | varchar(20) | `new, active, left, blocked` (কাস্টমার জীবনচক্র)। সীমিত/বন্ধ/মেয়াদোত্তীর্ণ অবস্থা **সংযোগ থেকে derived** (`service_level`, `expires_on`), এখানে নকল রাখা হয় না; তালিকা-ফিল্টারের জন্য দরকারে cached `service_summary` |
| joined_at, left_at | | |
| referred_by | FK customers null | |
| portal_password/otp meta | | OTP লগইন |
| tags json, notes | | |
| legacy_meta json | | migration |
ইনডেক্স: `(phone)`, `(code)`, `(status, pop_id)`, FULLTEXT/ngram `(name)`, `(reseller_id, status)`।

**customer_documents**: customer_id, type (`nid_front|nid_back|photo|agreement`), path 🔒 (এনক্রিপ্টেড স্টোরেজ), verified_by, verified_at।
**customer_status_history**: customer_id, from, to, reason, by_user, at।

**connections** (এক কাস্টমারের একাধিক)
| কলাম | নোট |
|---|---|
| id, uuid, customer_id | |
| type | `pppoe|hotspot|static|corporate` |
| package_id | বর্তমান প্যাকেজ |
| router_id, pop_id | NAS |
| pppoe_username, username_scope | **tenant-wide unique** (🔑 `username_scope+pppoe_username`; `username_scope` সাধারণত `''`), সার্চ ইনডেক্স। RADIUS-প্রস্তুত ও রাউটার বদলে সংঘাত নেই। ব্যতিক্রম শুধু migration: legacy-তে একই username দুই রাউটারে থাকলে `username_scope = router_id` আর "RADIUS-পূর্ব সংশোধন" তালিকায় (07 ডক §১৪)। নতুন username সবসময় সব scope-এর বিপরীতে যাচাই |
| pppoe_password 🔒 | |
| static_ip, ip_pool_id, mac_address | |
| onu_id | FK null |
| billing_type | `prepaid_invoice|postpaid|recharge` |
| billing_cycle | `calendar_month|anniversary|custom` |
| billing_day | cycle anchor দিন |
> `billing_type/billing_cycle/billing_day` তৈরির সময় কার্যকর setting থেকে বসানো (materialized); **কলামই সত্য**। চলমান সংযোগে বদল শুধু **Billing conversion** অপারেশনে (প্রিভিউ, রূপান্তর নিয়ম, অনুমোদন, audit; 10 ডক §২১), setting বদলে নীরবে নয়।
| next_bill_date, paid_until (DATE) | ইনভয়েস-ভিত্তিক (prepaid_invoice/postpaid) |
| expires_on, valid_from (DATE), validity_anchor_day | `recharge` মডেলের মেয়াদ (শেষ সচল দিন, anchor); ইনডেক্স `(billing_type, expires_on, status)` |
| status | `pending, active, paused, terminated` (জীবনচক্র; সীমাবদ্ধতা এখন `service_level` ও `connection_holds`-এ, 12-suspension-state-machine.md) |
| service_level | `full|restricted|disabled` (desired; **holds থেকে গণনা, সরাসরি সেট নয়**) |
| state_version, suspend_stage, stage_since | কমান্ড supersede ও escalation ladder |
| actual_level, actual_level_at, sync_status (`in_sync|pending|failed|unknown`) | রাউটারে যা আছে (reconcile) |
| activated_at, terminated_at | |
| installation_fee_minor, install_by | |
ইনডেক্স: `(customer_id)`, `(router_id, status)`, `(next_bill_date, status)`, `(paid_until)`।
> grace ও promise-এর জন্য আলাদা `grace_until` কলাম নেই: grace গণনা করা হয় (`due/expiry + grace_days`), promise ও আংশিক-পেমেন্ট বিরতি hold-এর `deferred_until`-এ।

**connection_holds**: connection_id, reason_code (`billing_overdue|validity_expired|reseller_funds|kyc_pending|manual_admin|abuse_legal|fraud_hold|customer_pause|migration_hold`), level (`restricted|disabled`), source, set_at, set_by, expires_at, deferred_until, note, cleared_at, cleared_by, meta json। সক্রিয়ের জন্য unique `(connection_id, reason_code)` (generated column: `cleared_at IS NULL` হলে key, নইলে NULL)।
**suspension_exemptions** (ট্যাগ নয়, অনুমতি-নিয়ন্ত্রিত): connection_id বা customer_id, reason, expires_at (বাধ্যতামূলক), created_by, approved_by, approval_id, revoked_at। শুধু `service.exempt` permission (13 ডক)। মাসিক exempt রিপোর্ট owner-কে।
**suspension_runs**: run_key unique, kind, status (`running|completed|held_for_approval|approved|canceled`), candidates, executed, skipped_by_guard json, preview json, approved_by, started_at, finished_at।
**network_commands**-এ বাড়তি কলাম: `state_version`, `target_level`, `sequence_no`, `priority`, `superseded_at`।
**connection_events**: connection_id, type (`activated|suspended|reactivated|package_changed|ip_changed|…`), data json, by (`system|user`), at।
**scheduled_package_changes**: connection_id, from_package_id, to_package_id, mode (`immediate|next_cycle`), effective_on (DATE), status (`pending|applied|canceled`), priced_invoice_id (ইনভয়েসে নতুন দাম ধরা হলে), 🔑 `connection_id+effective_on+to_package_id` unique, applied_at। ইনভয়েস শুধু দাম পড়ে; `package_id` ও রাউটার profile বদল হয় `effective_on`-এ (10 ডক §১০)।
**promises**: connection_id/customer_id, promised_until (DATETIME), amount_minor, by_user, status, note। কার্যকর হয় সংশ্লিষ্ট বিলিং hold-এর `deferred_until` দিয়ে; `expires_on` বা ইনভয়েস কখনো বদলায় না।

### ২.৪. নেটওয়ার্ক
**routers**: name, type (`mikrotik|bdcom|huawei|radius`), host, port, use_ssl, api_user 🔒, api_password 🔒, connectivity (`vpn|public_api`, ডিফল্ট `vpn`), tunnel_uuid (central `router_tunnels`), pop_id, status (`up|down|unknown`), last_seen_at, ros_version, write_owner (`legacy|new`), mode (`normal|shadow`), notes। API user সবসময় minimal-privilege group (03 ডক)।
**router_profiles**: router_id, name, package_id nullable, rate_limit, address_pool, `restricted` bool (walled garden), synced_at।
**ip_pools**: router_id, name, range, gateway, type (`dynamic|static|restricted`)।
**ip_assignments**: ip, connection_id, from, to (ইতিহাস; static IP ডুপ্লিকেট প্রতিরোধ: unique active ip)।
**olts**: name, vendor, host, snmp/cli 🔒, pop_id, status।
**onus**: olt_id, pon_port, serial unique, mac, customer_connection_id, rx_power_dbm, tx_power_dbm, status (`online|offline|los`), last_polled_at।
**network_commands** (outbox, মূল টেবিল)
| কলাম | নোট |
|---|---|
| id, router_id, connection_id | |
| command | `create_secret, disable_secret, enable_secret, remove_secret, set_profile, disconnect_session, set_queue…` |
| payload json | |
| 🔑 command_key | unique, **সংস্করণ-ভিত্তিক, তারিখ-ভিত্তিক নয়**: সার্ভিস স্তর `svc:{connection_id}:{state_version}:{step}`; অন্যান্য `{command}:{entity}:{entity_version}` (তারিখ-ভিত্তিক key একই দিনে দ্বিতীয় suspend আটকে দিত) |
| status | `pending, running, succeeded, failed, dead, superseded, skipped_shadow` |
| attempts, next_attempt_at, last_error | |
| requested_by (`system|user`), correlation_id | |
| created_at, finished_at | |
ইনডেক্স: `(status, next_attempt_at)`, `(router_id, status)`।
**network_command_attempts**: command_id, started_at, finished_at, outcome, error, router_response (সংক্ষিপ্ত)।
**online_sessions** (বর্তমান ছবি): connection_id, router_id, session_id, ip, caller_mac, uptime_sec, started_at, last_seen_at।
**router_snapshots** (cutover-পূর্ব ও ম্যানুয়াল, 07 ডকেও এই নাম): router_id, kind (`pre_cutover|manual`), content (file/object path), taken_at।
**shadow_command_log** (07 ডকেও এই নাম): router_id, connection_id, command, payload, would_run_at, reason। Shadow-এ "যে কমান্ড চালাতো" তার লগ।
**reconcile_findings**: router_id, connection_id nullable, kind (`drift|external_change|unknown_secret|unknown_session|missing_secret`), desired json, actual json, action (`reverted|adopted|alerted`), detected_at, resolved_at। দৈনিক "বাহ্যিক পরিবর্তন" রিপোর্ট owner-কে (12 ডক §৫.৫)।

**Session/IP লগ (কমপ্লায়েন্স, বন্ধ করা যায় না):**
- **`session_history`:** connection_id, router_id, session_id, ip, mac, started_at, ended_at, terminate_cause, bytes_in, bytes_out। মাসিক partition (PK-তে `started_at` থাকবে)। "এই সময়ে এই IP কার ছিল" প্রশ্নের উত্তর এখান থেকে। Retention = `compliance.ip_log_retention_days` (প্রস্তাব ৩৬৫ দিন, platform-লক, আইনি sign-off সাপেক্ষ; 15 ডক §খ.১); প্রথম `compliance.ip_log_live_days` (১৮০) দিন MySQL-এ, বাকিটা সংকুচিত ও এনক্রিপ্টেড আর্কাইভে। Tenant মেয়াদ নামাতে পারে না।
- **`cgnat_mappings`** (NAT করা ISP-র জন্য, `compliance.nat_log_mode = deterministic`): router_id, private_ip (বা ছোট range), public_ip, port_start, port_end, effective_from, effective_to। প্রতিটি প্রাইভেট IP নির্দিষ্ট public IP + port block-এ বাঁধা, তাই "এই public IP:port, এই সময়ে" থেকে প্রাইভেট IP, তারপর `session_history` থেকে কাস্টমার পাওয়া যায়; প্রতি-সংযোগের NAT log রাখতে হয় না। ম্যাপিং বদলালে পুরোনো সারি বন্ধ হয়ে নতুন সারি (ইতিহাস মোছে না)। মোড `external_syslog` হলে NAT log ISP-র নিজের সার্ভারে, এই টেবিল খালি (15 ডক §খ.৩)।
- **`compliance_lookups`** (audit): user_id, query (ip, port, at), reason, result_connection_ids, created_at। প্রতিটি IP অনুসন্ধান এখানে, মুছে ফেলা যায় না।

**Usage ডেটা (বিলিংয়ের জন্য জরুরি নয়, সাপোর্ট ও রিপোর্টের জন্য):** ইন্টারনেট ফ্ল্যাট-রেট বিক্রি হয়, তাই বিল গণনায় ডেটা-ব্যবহার লাগে না। এটা রাখা হয় "কাস্টমার কতটা ব্যবহার করছে, কেন বারবার ডিসকানেক্ট" দেখতে, FUP ও রিপোর্টের জন্য।
- **`usage_daily`:** connection_id, usage_date, bytes_in, bytes_out, sessions, online_seconds (unique `connection_id+usage_date`)। গ্রাফ ও টপ-ইউজার রিপোর্টের জন্য।
- **`usage_hourly`** (ঐচ্ছিক, ডিফল্ট বন্ধ): peak-hour বিশ্লেষণ।
- **কনফিগারযোগ্য:** `usage.collection_level` = `sessions_only | daily | hourly` (aggregate-এর স্তর; `session_history` সবসময় চলে), `usage.retention_days` (aggregate)। শুরুতে MySQL; কাস্টমার সংখ্যা ও রেকর্ড অনেক বাড়লে ClickHouse-এ সরানো হবে (অ্যাপে repository ইন্টারফেস আড়ালে রাখা হবে)।

### ২.৫. বিলিং ও লেজার (সবচেয়ে সংবেদনশীল)

#### Ledger (double-entry, append-only)
**ledger_accounts**: code unique, name, type (`asset|liability|income|expense|equity`), party_type nullable (`customer|reseller|money_account|null`), is_system।
সিস্টেম অ্যাকাউন্ট: `AR_CUSTOMER`, `CASH_ON_HAND`, `BKASH_CLEARING`, `NAGAD_CLEARING`, `BANK`, `REVENUE_SUBSCRIPTION`, `REVENUE_CONNECTION_FEE`, **`UNEARNED_REVENUE`** (liability; অগ্রিম ইনভয়েস/রিচার্জের অনার্জিত আয়), `VAT_PAYABLE`, `DISCOUNT_GIVEN`, `CUSTOMER_WALLET` (liability), `RESELLER_WALLET` (liability), **`RESELLER_WHOLESALE_CLEARING`** (liability; ইনভয়েসে আগাম কাটা wholesale, 10 ডক §১১), `COMMISSION_EXPENSE`, **`RESELLER_COMMISSION_EXPENSE`** (expense; এজেন্ট-রিসেলারের margin, gross উপস্থাপনে; 10 ডক §১১), `RESELLER_MARGIN_PAYABLE` (liability), `LATE_FEE_REVENUE`, `WRITE_OFF_EXPENSE`, **`BAD_DEBT_RECOVERED`** (income; write-off-এর পরে আদায়), **`AIT_RECEIVABLE`**, **`VDS_RECEIVABLE`** (asset; কর্পোরেট কাস্টমারের উৎসে কাটা আয়কর ও VAT, সার্টিফিকেটে সমন্বয়), `GATEWAY_FEE_EXPENSE`, `OPENING_BALANCE_EQUITY`।
> `CASH_ON_HAND`, `BKASH_CLEARING`, `NAGAD_CLEARING`, `BANK` হলো control অ্যাকাউন্ট; প্রতিটি লাইনে `party_type = money_account` দিয়ে **কোন নম্বর/ড্রয়ার/collector** তা চিহ্নিত।

**money_accounts** (টাকা কোথায় আছে): type (`cash_drawer|collector_cash|bkash|nagad|rocket|bank|gateway`), name, msisdn/account_no, holder_user_id nullable (collector/teller), branch_id, ledger_account_id, sms_forwarder_device_id nullable, is_active। প্রতি bKash/Nagad নম্বর আলাদা, তাই নম্বর-ভিত্তিক reconcile ও ব্যালান্স-চেইন (11 ডক §৭.৪) সম্ভব; collector ও কাউন্টার স্টাফের হাতে কত নগদ তা ledger থেকেই আসে।

**journals**: id, uuid, type (`invoice|payment|allocation|refund|adjustment|opening_balance|topup|commission|settlement|revenue_recognition|reversal`), posted_at, business_date (DATE), ref_type, ref_id, 🔑 idempotency_key unique, reversal_of nullable, memo, created_by।
**journal_lines**: journal_id, account_id, party_type, party_id, debit_minor, credit_minor (CHECK: একটিই >0), connection_id nullable।
**নিয়ম:** প্রতিটি journal-এর `SUM(debit)=SUM(credit)` (অ্যাপ + টেস্ট + রাতের চেক জব)। **UPDATE/DELETE নিষিদ্ধ** (DB ট্রিগার বা অ্যাপ-স্তরে নিষেধ); ভুল হলে `reversal`। সব ledger পোস্টিং মূল ব্যবসায়িক transaction-এর **ভেতরে**; event consumer কখনো journal লেখে না।
**party_balances** (cache): **account_id**, party_type, party_id, balance_minor, last_journal_id; 🔑 `account_id+party_type+party_id`। কাস্টমারের AR ও wallet আলাদা সারি (একসাথে বকেয়া ও wallet থাকতে পারে)। একই transaction-এ আপডেট; রাতের জব journal_lines থেকে পুনর্গণনা করে অমিল ধরে। পার্টিহীন সিস্টেম অ্যাকাউন্টের (REVENUE ইত্যাদি) cache সারি নেই, কারণ সব পেমেন্টে একই সারি লক হলে hot-row হয়; সেগুলোর ব্যালান্স journal_lines aggregate/দৈনিক snapshot থেকে।

#### ইনভয়েস
**invoices**: id, uuid, invoice_no unique, customer_id, billing_mode (`per_connection|consolidated`, ইনভয়েস তৈরির সময়ের মান জমা), connection_id nullable (consolidated হলে null; আইটেমে থাকে), type (`subscription|connection_fee|late_fee|adjustment|other`), period_start, period_end (DATE), issue_date, due_date, subtotal_minor, discount_minor, vat_minor, total_minor, **paid_minor (cache)**, status (`draft|issued|partial|paid|void|written_off`), revenue_recognized_at (অগ্রিম ইনভয়েসে period শুরুর দিনে সেট), (ইনভয়েস-স্তরে unique নেই; "এক সাইকেলে একবার" নিয়ম `invoice_items.active_item_key`-এ), voided_by, void_reason, journal_id, policy_snapshot json (তৈরির সময়ের নিয়ম: billing_mode, cycle, proration, VAT, রাউন্ডিং, wholesale/retail; বিস্তারিত 10-billing-engine.md)।
**invoice_items**: invoice_id, connection_id nullable, kind (`package|proration|connection_fee|device|static_ip|addon|discount|vat|late_fee|adjustment`), period_start, period_end, description, qty, unit_minor, amount_minor, meta json, item_key nullable (যেমন `sub:conn:{id}:{period_start}`, `latefee:{invoice_id}`), voided_at (ইনভয়েস void হলে একই transaction-এ সেট), 🔑 **`active_item_key`** = generated `IF(voided_at IS NULL, item_key, NULL)` unique। ফলে void ইনভয়েসের key মুক্ত হয় আর **void + সংশোধিত নতুন ইনভয়েস** সম্ভব, কিন্তু সক্রিয় অবস্থায় ডুপ্লিকেট অসম্ভব। Issued ইনভয়েসে নতুন আইটেম কখনো যোগ হয় না (late fee আলাদা `late_fee` ইনভয়েস)।
> **বিলিং মোড কনফিগারযোগ্য:** `per_connection` হলে প্রতি সংযোগের জন্য আলাদা ইনভয়েস, `consolidated` হলে কাস্টমারের সব সংযোগের আইটেম একটি ইনভয়েসে। দুই ক্ষেত্রেই ব্যালান্স কাস্টমার-স্তরে। মোড বদলালে পরের সাইকেল থেকে কার্যকর, পুরোনো ইনভয়েস অপরিবর্তিত।
**recharges** (`billing_type = recharge`, ইনভয়েসের বদলে): connection_id, customer_id, package_id, period_start, period_end (= নতুন expires_on), months, price_minor, vat_minor, total_minor, receipt_no unique, source (`wallet|reseller|manual`), journal_id, policy_snapshot json, recharge_key (`conn:{id}:{period_start}`), reversed_at, 🔑 **`active_recharge_key`** = generated `IF(reversed_at IS NULL, recharge_key, NULL)` unique (উল্টানোর পরে একই period আবার রিচার্জ সম্ভব), created_by। বিস্তারিত: 10-billing-engine.md §২০।
**billing_runs**: run_key unique (`invoice-gen:2026-12-05`), kind, status, started_at, finished_at, stats json। সব schedule job-এর idempotency।
**credit_notes**: invoice_id, amount_minor, reason, journal_id।

#### পেমেন্ট
**payments**: id, uuid, receipt_no unique, customer_id (বা party reseller), amount_minor, method (`cash|bkash|nagad|rocket|bank|card|wallet`), channel (`counter|collector|portal|gateway|sms_match|reseller`), money_account_id (টাকা কোন নম্বর/ড্রয়ার/collector-এ এলো), target_connection_id nullable (কোন সংযোগের জন্য; 10 ডক §৭ multi-connection নীতি), trx_id, sender_msisdn, status (`pending|pending_verification|completed|failed|reversed`), received_by, collector_id nullable, teller_session_id nullable, settlement_id nullable, 🔑 idempotency_key unique, 🔑 `method+trx_id` unique (trx_id থাকলে), received_at (প্রকৃত সময়, অফলাইনে ডিভাইসের), business_date, journal_id, notes।
**payment_allocations**: payment_id, invoice_id nullable, target (`invoice|wallet`), amount_minor, journal_id। (একটি পেমেন্ট একাধিক ইনভয়েসে ভাগ হতে পারে)
**payment_tax_deductions** (কর্পোরেট কাস্টমারের উৎসে কর কর্তন; 10 ডক §৭, 15 ডক §ক.৫): payment_id, kind (`ait|vds`), amount_minor, certificate_no, certificate_date, status (`awaiting_certificate|received|rejected`), received_at, journal_id। পেমেন্টের মোট নিষ্পত্তি = `amount_minor` (নগদ) + কর্তন; allocation এই মোট দিয়ে হয়। `rejected` হলে reversal journal, AR আবার খোলে।
**incoming_payments** (gateway/SMS থেকে আসা, কাস্টমারে ম্যাচের আগের অবস্থা)
| কলাম | নোট |
|---|---|
| provider, trx_id | 🔑 `provider+trx_id` unique |
| amount_minor, sender_msisdn, received_at, raw json | |
| source | `gateway_webhook|sms_forward|manual_entry` |
| status | `unmatched|auto_matched|manual_matched|applied|rejected|duplicate|conflict` (`conflict` = ম্যানুয়াল TrxID-এর সাথে amount/প্রেরক মেলেনি, 11 ডক §৮) |
| money_account_id, balance_after_minor, chain_status | কোন নম্বরে এলো; SMS-এর ব্যালান্স; ব্যালান্স-চেইন `ok|broken|unknown` (11 ডক §৭.৪) |
| matched_customer_id, match_confidence, match_reason | |
| payment_id | প্রয়োগের পর |
**gateway_accounts**: provider, mode (`live|test`), owner (`tenant|platform`), credentials 🔒, webhook_secret 🔒, webhook_token_hash, last_verified_at, is_active।
**Payment ফ্লোর বাড়তি টেবিল** (বিস্তারিত 11-payment-flow.md §১২): `payment_intents`, `payment_events`, `payment_claims`, `customer_payment_numbers`, `sms_forwarder_devices`, `gateway_settlements`, `reconciliation_runs/items`। `incoming_payments`-এ বাড়তি কলাম: `verified_at`, `verification_source`, `device_id`, `parser_version`, `claimed_by_claim_id`, `match_candidates json`। Central-এ `sms_parser_rules` (সব tenant-এ শেয়ার)।
> আলাদা `wallets` টেবিল নেই: wallet ব্যালান্স = `party_balances` (account `CUSTOMER_WALLET`/`RESELLER_WALLET`), প্রকৃত সত্য = ledger।
> **সিদ্ধান্ত:** কাস্টমারের wallet ও advance **একই অ্যাকাউন্ট** (`CUSTOMER_WALLET`)। Advance মানে wallet-এ ক্রেডিট; পরের ইনভয়েসে নীতি অনুযায়ী স্বয়ংক্রিয় বা ম্যানুয়ালি প্রয়োগ।

#### ডিসকাউন্ট ও অন্যান্য
**discounts**: customer_id/connection_id, type (`fixed|percent`), value, applies_to (`all|package`), valid_from, valid_to, approved_by, reason, is_active।
**refunds**: payment_id, amount_minor, reason, approved_by, journal_id, status।
**vat_rates**: name, rate_bp (basis points; ৫% = 500), effective_from, effective_to।

### ২.৬. রিসেলার
**resellers**: uuid, user_id, name, phone, kind (`agent|licensed`; `licensed` = নিজস্ব BTRC লাইসেন্সধারী sub-ISP, তাকে আলাদা tenant-এ নেওয়ার সুপারিশ, 15 ডক §ক.৪), license_no nullable, parent_id nullable, path (materialized path `/1/5/9/`), level, status, credit_limit_minor, collection_mode (`reseller_wallet|wholesale_prepaid|isp_direct`, নিচের নোট), wholesale_deduct_on (`invoice|payment|activation`), commission_type (`percent|per_user|margin`), commission_value, branding json, wallet_low_threshold_minor।
> **সিদ্ধান্ত (ডিফল্ট `reseller_wallet`):** রিসেলারের কাস্টমারের পেমেন্ট **রিসেলারের wallet-এ** জমা হয় (`RESELLER_WALLET`)। প্রতিটি বিল/নবায়নে ISP-র wholesale অংশ ওই wallet থেকে স্বয়ংক্রিয় কাটা হয় (`wholesale_deduct_on`)। ফলে wallet-এ থাকে রিসেলারের মার্জিন ও অগ্রিম; ISP-কে টাকা দিতে রিসেলার top-up/settlement করে। ব্যালান্স `credit_limit_minor`-এর নিচে গেলে নতুন activation/নবায়ন আটকায় (নীতি কনফিগারযোগ্য)।
> অন্য মোড: `wholesale_prepaid` (রিসেলার আগে top-up করে, কাস্টমারের টাকা রিসেলার নিজের কাছে রাখে, শুধু wholesale কাটে), `isp_direct` (পেমেন্ট ISP-র কাছে, রিসেলার শুধু কমিশন পায়)।
> **নিয়ম:** wholesale কাটা কখনো `AR_CUSTOMER` সরাসরি স্পর্শ করে না; ইনভয়েস-সময়ের কাটা যায় `RESELLER_WHOLESALE_CLEARING`-এ (10 ডক §১১)। ফলে `Σ AR_CUSTOMER = Σ বকেয়া ইনভয়েস` সবসময় সত্য। মৌলিক বিকল্প মডেল (রিসেলার = ISP-র কাস্টমার, retail হিসাব রিসেলারের sub-ledger) হিসাবরক্ষকের সিদ্ধান্ত-সাপেক্ষ (roadmap ব্লকার #২৬)।
**reseller_topups**: reseller_id, amount_minor, method, trx_id, status, payment/journal_id, 🔑 `method+trx_id`।
**reseller_commissions**: reseller_id, source_payment_id/invoice_id, amount_minor, status (`accrued|paid|reversed`), period, journal_id, 🔑 `reseller_id+source_payment_id` unique।

### ২.৭. কালেকশন (ফিল্ড) ও Offline sync
**collector_routes**: collector_id, name, pop_id/zone_id, days_of_week।
**collector_assignments**: collector_id, customer_id, route_id।
**teller_sessions** (কাউন্টারে নগদ নেওয়া স্টাফ): user_id, money_account_id (ক্যাশ ড্রয়ার), opened_at, closed_at, opening_float_minor, status (`open|closed`)। খোলা সেশন ছাড়া কাউন্টারে নগদ নেওয়া যায় না।
**settlements** (collector ও teller উভয়ের): holder_type (`collector|teller`), user_id, money_account_id, business_date, expected_minor (ledger থেকে), submitted_minor, difference_minor, status (`open|submitted|approved|disputed`), approved_by (≠ user_id), journal_id (Dr অফিস ক্যাশ/ব্যাংক / Cr holder-এর money_account)।
**offline_sync_batches**: device_id, client_batch_uuid (🔑 unique), user_id, payload_hash, status, received_at, processed_at, error। অফলাইনে করা পেমেন্ট `payments.idempotency_key = client_uuid` দিয়ে ডুপ্লিকেট-মুক্ত। অফলাইন পেমেন্ট `collector.offline.max_hours`-এর মধ্যে sync হলে backdate-সীমা প্রযোজ্য নয় (`received_at` আসল সময়); সেই মাস period-lock হয়ে গেলে `business_date` = sync-এর দিন, আসল সময় আলাদা রাখা।

### ২.৮. সাপোর্ট ও টাস্ক
**ticket_categories**, **sla_policies** (priority, first_response_min, resolve_min),
**tickets**: code, customer_id, connection_id, category_id, priority, status (`open|assigned|in_progress|resolved|closed`), assigned_to, sla_due_at, opened_by, channel, resolved_at।
**ticket_messages**: ticket_id, user_id/customer, body, attachments json, is_internal।
**tasks**: type (`install|repair|relocation|disconnect|collect`), ticket_id nullable, customer_id, assigned_to, scheduled_at, status, lat/lng check-in, completion_notes, photos json।

### ২.৯. ইনভেন্টরি
**inventory_items** (sku, name, category, unit, track_serial), **inventory_stock** (item_id, location_id, qty), **inventory_locations** (store, technician, customer), **inventory_moves** (item_id, from, to, qty, serial, ref_type/ref_id, by_user, at), **assets** (serial unique, item_id, status, assigned_to_customer_id, assigned_to_user_id)।

### ২.১০. অ্যাকাউন্টিং (সরল), স্টাফ, টার্গেট
**expense_categories**, **expenses** (category, amount_minor, paid_from (cash/bank/bkash), date, vendor, note, attachment, journal_id, approved_by),
**incomes_other** (non-subscription আয়: journal-এর মাধ্যমে),
**employees** (user_id nullable, name, designation, salary_minor, joined_at, status), **salary_sheets** (month, status), **salary_items** (employee_id, base, bonus, deduction, net, paid_at, journal_id), **attendance** (পরে),
**business_targets**: period (YYYY-MM), metric (`new_customers|collection|…`), target_value, scope (branch/zone/user)।
Income/Expense/Statement/Balance Sheet রিপোর্ট সরাসরি `journal_lines` থেকে।

### ২.১১. মেসেজিং
**sms_templates**: key (`due_reminder`, `payment_received`, `suspended`, `reactivated`, `outage`…), body_bn, body_en, variables json, is_active।
**sms_messages** (outbox): to, body, category (`otp|transactional|reminder|promo`; quiet hours শুধু reminder/promo-তে), encoding (`gsm|unicode`), segments, cost_credits, status (`queued|sent|delivered|failed|simulated`; `simulated` = shadow মোডে পাঠানো হয়নি), provider_msg_id, ref_type/ref_id, 🔑 `dedupe_key` unique (যেমন `due:inv123:d-3`), sent_at।
**sms_gateways**: provider, sender_id/masking, credentials 🔒, is_default (tenant নিজের gateway ব্যবহার করলে)।
**notifications**: customer_id, channel (`sms|whatsapp|push`), template_key, status, ref।

### ২.১২. পোর্টাল, রেফারেল
**referrals**: referrer_customer_id, referred_customer_id, status, reward_minor, journal_id। **portal_sessions/otp_codes**: phone, code_hash, expires_at, attempts।

### ২.১৩. Migration (বিস্তারিত 07 ডকে)
`migration_batches, migration_rows, migration_mappings, migration_links, migration_reports, migration_balances` (IMPORTED/SHADOW পর্যায়ের বকেয়া/advance; ledger-এ নয়), আর নেটওয়ার্ক অংশে `router_snapshots`, `shadow_command_log` (২.৪)। আর্কাইভ: `archive_invoices, archive_payments` (read-only, ব্যালান্সে প্রভাব নেই)। Opening balance ledger-এ যায় **শুধু আর্থিক cut-off-এ** (07 ডক §৫)।

### ২.১৪. সিস্টেম
**domain_events** (outbox: id, name, version, aggregate_type/id/seq, payload json, correlation_id, causation_id, status, available_at, dispatched_at), **processed_events** (consumer, event_id; unique), **idempotency_keys** (scope, key, request_hash, response, status, expires_at), **operations** (অ্যাসিঙ্ক কাজ: type, status, progress, result_url), Sanctum **personal_access_tokens** (abilities, device) — বিস্তারিত 14-api-and-events.md; **job_runs** (🔑 run_key unique), **failed_jobs**, **cache/locks** (Redis), **files** (disk, path, size, owner_type/id)।

---

## ৩. মূল সম্পর্ক (ER সংক্ষেপ)
```mermaid
erDiagram
  TENANTS ||--o{ TENANT_DOMAINS : has
  TENANTS ||--|| SAAS_SUBSCRIPTIONS : has
  BRANCHES ||--o{ ZONES : has
  ZONES ||--o{ POPS : has
  RESELLERS ||--o{ CUSTOMERS : owns
  CUSTOMERS ||--o{ CONNECTIONS : has
  CUSTOMERS ||--o{ INVOICES : billed
  CONNECTIONS }o--|| PACKAGES : on
  CONNECTIONS }o--|| ROUTERS : via
  CONNECTIONS |o--o| ONUS : uses
  INVOICES ||--o{ INVOICE_ITEMS : has
  PAYMENTS ||--o{ PAYMENT_ALLOCATIONS : split
  INVOICES ||--o{ PAYMENT_ALLOCATIONS : paid_by
  JOURNALS ||--o{ JOURNAL_LINES : has
  PAYMENTS }o--|| JOURNALS : posts
  INVOICES }o--|| JOURNALS : posts
  INCOMING_PAYMENTS |o--o| PAYMENTS : becomes
  CONNECTIONS ||--o{ NETWORK_COMMANDS : triggers
  TICKETS }o--|| CUSTOMERS : about
```

## ৪. গুরুত্বপূর্ণ ইনভ্যারিয়েন্ট (DB ও টেস্ট দিয়ে প্রয়োগ)
1. প্রতিটি journal: `SUM(debit) = SUM(credit)`।
2. `journal_lines` ও `journals` আপডেট/ডিলিট নেই; ভুল = `reversal`।
3. ইনভয়েসের `paid_minor` = সংশ্লিষ্ট `payment_allocations` যোগফল; `party_balances` (account+party) = `journal_lines` যোগফল। রাতের জব অমিল পেলে অ্যালার্ট।
4. এক connection-এ এক period-এ একটাই **সক্রিয়** subscription আইটেম (`invoice_items.active_item_key` unique), বিলিং মোড যাই হোক; একইভাবে একটাই সক্রিয় রিচার্জ (`active_recharge_key`)।
5. একই `method+trx_id` দুই payment হয় না।
6. tenant-এ `pppoe_username` ইউনিক (migration ব্যতিক্রম `username_scope`); static IP একসাথে দুই active connection-এ নয়।
7. Shadow router-এ কোনো `network_commands` `running/succeeded` হবে না (`skipped_shadow` মাত্র); shadow tenant-এ কোনো `sms_messages` `sent` হবে না (`simulated` মাত্র)।
8. Customer-এর সব আর্থিক সারি `customer_id` ছাড়া থাকতে পারবে না।
9. প্রতি কাস্টমারে `AR_CUSTOMER` ব্যালান্স = তার বকেয়া ইনভয়েসের যোগফল (wholesale কাটা AR স্পর্শ করে না)।
10. `UNEARNED_REVENUE` = যেসব ইনভয়েস/রিচার্জ period-এর আয় এখনো স্বীকৃত হয়নি তাদের নেট যোগফল।

## ৫. প্রধান কুয়েরি ও ইনডেক্স
| ব্যবহার | ইনডেক্স |
|---|---|
| কাস্টমার সার্চ (ফোন/ID/PPPoE/IP/নাম) | `customers(phone)`, `customers(code)`, `connections(pppoe_username)`, `connections(static_ip)`, ngram `customers(name)` |
| আজ যাদের বিল হবে | `connections(next_bill_date, status)` |
| আজ suspend হওয়ার কথা | `invoices(status, due_date)` + `connections(billing_type, expires_on, status)` + `connection_holds(connection_id, cleared_at)` |
| Previous Due / Full Paid | `invoices(customer_id, status)` অথবা `party_balances(balance_minor)` |
| Unmatched পেমেন্ট কিউ | `incoming_payments(status, received_at)` |
| কমান্ড কিউ | `network_commands(status, next_attempt_at)` |
| Collector রুট | `collector_assignments(collector_id)` + `party_balances` |
| রিপোর্ট (আয়-ব্যয়) | `journal_lines(account_id, journal_id)`, `journals(business_date, type)` |

## ৬. পারফরম্যান্স ও রক্ষণাবেক্ষণ
- বড় টেবিল (`audit_logs`, `sms_messages`, `network_command_attempts`, `online_sessions` ইতিহাস) তারিখ অনুযায়ী partition; retention নীতি (যেমন ১২–২৪ মাস, পরে archive)।
- `party_balances`/ইনভয়েস `paid_minor` caches: লেখার সময় row lock (`SELECT … FOR UPDATE`) ও একই transaction।
- Read replica রিপোর্টের জন্য (পরে)।
- Backup: tenant-স্তরে dump + binlog; PITR; restore ড্রিল।
- **Tamper-evidence (প্রস্তাবিত):** `audit_logs` ও `journals`-এ hash-chain (`prev_hash`, `hash`)। প্ল্যাটফর্মের break-glass DB অ্যাক্সেস থাকায় বিরোধে প্রমাণ শক্তিশালী হয়; রাতের জব চেইন যাচাই করে।
- Migration: tenant DB-তে backward-compatible (expand → migrate → contract) পরিবর্তন, ডাউনটাইম ছাড়া।

## ৭. Seed (প্রতি নতুন tenant)
সিস্টেম `ledger_accounts`, ডিফল্ট roles/permissions, `number_sequences`, `sms_templates` (বাংলা), `vat_rates`, ডিফল্ট `settings`, ticket categories, `expense_categories`।

## ৮. সিদ্ধান্ত (বন্ধ)
| # | বিষয় | সিদ্ধান্ত |
|---|---|---|
| 1 | একাধিক সংযোগের বিল | **কনফিগারযোগ্য:** `per_connection` বা `consolidated` (tenant ডিফল্ট, কাস্টমার-স্তরে override)। ব্যালান্স সবসময় কাস্টমার-স্তরে |
| 2 | Wallet ও advance | একই অ্যাকাউন্ট (`CUSTOMER_WALLET`) |
| 3 | মুদ্রা | শুধু BDT |
| 4 | Usage ডেটা | শুরুতে MySQL-এ session history + দৈনিক aggregate; স্তর ও retention কনফিগারযোগ্য; পরে ClickHouse |
| 5 | রিসেলারের কাস্টমারের পেমেন্ট | ডিফল্ট রিসেলারের wallet-এ; রিসেলার-ভেদে মোড কনফিগারযোগ্য |
| 6 | ইউজার | tenant-বদ্ধ (প্রতি ISP-র আলাদা) |
| 7 | PPPoE username | tenant-wide unique (RADIUS-প্রস্তুত), migration-এ নিয়ন্ত্রিত ব্যতিক্রম |
| 8 | আয় স্বীকৃতি | অগ্রিম ইনভয়েস/রিচার্জ `UNEARNED_REVENUE`-এ, service period শুরুতে REVENUE (হিসাবরক্ষকের চূড়ান্ত sign-off সাপেক্ষ) |
| 9 | টাকার অবস্থান | প্রতি নম্বর/ড্রয়ার/collector আলাদা `money_accounts` |
| 10 | Opening balance | ledger-এ শুধু আর্থিক cut-off-এ; তার আগে `migration_balances`-এ |
| 11 | সময়ের কলাম | `DATETIME` (UTC), `TIMESTAMP` নয় |

## ৯. কনফিগারেশন
সব কনফিগারযোগ্য নিয়ম, ডিফল্ট ও স্কোপ: [09-configuration.md](09-configuration.md)
