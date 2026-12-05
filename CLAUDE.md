# ISP SaaS Platform (Bangladesh)

Multi-tenant ISP billing and network automation SaaS. Plan lives in `docs/`.

## Stack
Laravel 13, PHP 8.5, MySQL 8, Redis (queue/cache/lock, `predis` client), Inertia + Vue 3 + Tailwind (admin UI), MikroTik API (RouterOS), FreeRADIUS (later phase). Decisions: docs/adr/.

## Local development
- Windows + jojo server (`D:\server`): site `isp.test`, PHP 8.5.12, MySQL 8.4, Redis 5, Mailpit. Queue and scheduler run as jojo workers (`queue:work`, `schedule:work`). PHP CLI needs the stack's ini (`PHPRC=D:\server\etc\php\8.5.12`).
- No `pcntl`/`posix` on Windows: Horizon and job timeouts only run on Linux (CI, staging, production). Do not treat queue behaviour as verified until CI passes. See docs/adr/0003-dev-environment.md.

## Architecture rules
- Request -> Controller -> Service -> Repository. Controllers stay thin; business logic only in Services.
- PSR-12, Laravel best practices, strict types, typed properties, DTOs for service input.
- Database per ISP (tenant); central DB holds tenants, plans, SaaS subscription. Never query across tenant DBs.
- Tenancy is our own layer in `app/Domain/Tenancy` (no tenancy package): `TenantContext` set from the host, restored for queued jobs on `JobProcessing` before unserialize, tenant cache prefix, tenant disk, `tenant.{uuid}.` channels, scheduler fans out per-tenant jobs. Without a context the `tenant` connection must throw. See docs/adr/0002-own-tenancy-layer.md.
- Admin UI: Inertia pages and API controllers are both thin and call the same Services; never put sensitive fields in page props. See docs/adr/0001-admin-ui-inertia-vue.md.
- Money: store as BIGINT minor units (poisha), columns named `*_minor`; never float. All financial operations inside DB transactions. Schema: docs/08-db-schema.md.
- Ledger is append-only (double-entry style). Balances are derived, never edited in place.
- Idempotency required for: payment webhooks (key = gateway TrxID), scheduled jobs, router commands.
- All ledger postings (allocation, wallet auto-apply, auto-recharge, reseller wholesale/margin, commission) happen inside the originating DB transaction. Event consumers never write journals.
- Never call MikroTik API from business logic. Services dispatch commands through the `NetworkDriver` interface, executed by queued jobs (per-router lock, retry, circuit breaker). Routers are reached over a per-router VPN tunnel (default) or API-SSL restricted to our egress IP, with a minimal-privilege RouterOS API user. See docs/03-architecture.md.
- Desired-state vs actual-state: DB is the source of truth; a reconciliation job repairs our own drift and reports external manual changes and unknown secrets to the owner.
- Fail-open: if the platform, queue or router tunnel is down, no customer line is cut.
- Shadow mode (tenant `operating_mode = shadow`) means no external side effects at all: no router writes, no SMS, no gateway intents.
- SaaS read-only mode never blocks money-in paths (payments, matching, recharge, reactivation).
- Background work uses Redis queues (Horizon on Linux) with per-tenant concurrency limits enforced by our own job middleware (Redis funnel), not by Horizon. Timezone `Asia/Dhaka`. Time columns are `DATETIME` in UTC, never `TIMESTAMP`.
- Secrets (router credentials, gateway keys, NID images) are encrypted at rest with per-tenant data keys (envelope encryption).
- Tenant isolation tests cover HTTP, queued jobs, cache/lock keys, storage paths, broadcast channels and scheduled commands. Start on PHP-FPM; Octane only after isolation passes under it.
- Every critical business flow needs tests (billing, payment allocation, suspension/reactivation, tenant isolation).

## Configuration rule
- Business rules (grace days, billing mode, proration, suspension action, reseller collection mode, SMS schedule, etc.) are never hardcoded. Read them via `SettingsResolver` / policy DTOs; scope precedence connection > customer > package > reseller > pop > zone > branch > tenant > platform default (side scopes router, role, user only where a setting declares them); values are effective-dated. Catalog: docs/09-configuration.md.
- `billing.type`, `billing.cycle`, `billing.mode` are defaults for new connections/customers only; the connection/customer columns are the truth, and changing a live connection goes through an explicit billing conversion.
- Decided: BDT only; users are tenant-scoped; customer wallet and advance are one account; reseller customer payments go to reseller wallet by default (configurable per reseller); PPPoE usernames are tenant-wide unique; recharge payments made while the line is still up (grace/promise) extend from `expires_on`, and after a cut the new period starts from the payment date minus the days the line ran after expiry (served days are never free); financial cutover in migration happens once per tenant, router write-ownership moves in waves.

## Conventions
- Full code rules: docs/16-code-rules.md. Most-missed ones: `final` services/DTOs; services take readonly DTOs, never `Request` or raw arrays; domain code uses the injected `Clock`, not `now()`; no `float`/`round()`/`number_format()` in financial modules (use `Money::mulDivRound()`); writes to another module's tables only through that module's Service; Conventional Commits with the module as scope.
- Free and open-source only: no paid templates, UI kits, components or libraries (owner's decision). New dependencies must be MIT, BSD, Apache-2.0 or ISC (fonts SIL OFL); no AGPL/SSPL or "non-commercial" licenses. Never copy markup or CSS from paid templates. See docs/16-code-rules.md §১০.
- Frontend: `<script setup lang="ts">`, no `any`; colors only through theme tokens (`bg-primary`, `text-success`), never hex or raw palette classes for status; money via `MoneyText`/`formatMoney()` with lakh grouping; design rules in docs/05-ui-design.md §৩ and docs/adr/0004-ui-kit-and-theme.md.
- UI and messages: Bangla + English (lang files), Bangla numerals/dates optional per tenant.
- Audit log for every change to customer, package, invoice, payment, router.
