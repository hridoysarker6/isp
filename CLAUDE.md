# ISP SaaS Platform (Bangladesh)

Multi-tenant ISP billing and network automation SaaS. Plan lives in `docs/`.

## Stack
Laravel 13, PHP 8.5, MySQL 8, Redis (queue/cache/lock), MikroTik API (RouterOS), FreeRADIUS (later phase).

## Architecture rules
- Request -> Controller -> Service -> Repository. Controllers stay thin; business logic only in Services.
- PSR-12, Laravel best practices, strict types, typed properties, DTOs for service input.
- Database per ISP (tenant); central DB holds tenants, plans, SaaS subscription. Never query across tenant DBs.
- Money: store as BIGINT minor units (poisha), columns named `*_minor`; never float. All financial operations inside DB transactions. Schema: docs/08-db-schema.md.
- Ledger is append-only (double-entry style). Balances are derived, never edited in place.
- Idempotency required for: payment webhooks (key = gateway TrxID), scheduled jobs, router commands.
- All ledger postings (allocation, wallet auto-apply, auto-recharge, reseller wholesale/margin, commission) happen inside the originating DB transaction. Event consumers never write journals.
- Never call MikroTik API from business logic. Services dispatch commands through the `NetworkDriver` interface, executed by queued jobs (per-router lock, retry, circuit breaker). Routers are reached over a per-router VPN tunnel (default) or API-SSL restricted to our egress IP, with a minimal-privilege RouterOS API user. See docs/03-architecture.md.
- Desired-state vs actual-state: DB is the source of truth; a reconciliation job repairs our own drift and reports external manual changes and unknown secrets to the owner.
- Fail-open: if the platform, queue or router tunnel is down, no customer line is cut.
- Shadow mode (tenant `operating_mode = shadow`) means no external side effects at all: no router writes, no SMS, no gateway intents.
- SaaS read-only mode never blocks money-in paths (payments, matching, recharge, reactivation).
- Background work uses Redis queues (Horizon) with per-tenant concurrency limits. Timezone `Asia/Dhaka`. Time columns are `DATETIME` in UTC, never `TIMESTAMP`.
- Secrets (router credentials, gateway keys, NID images) are encrypted at rest with per-tenant data keys (envelope encryption).
- Tenant isolation tests cover HTTP, queued jobs, cache/lock keys, storage paths, broadcast channels and scheduled commands. Start on PHP-FPM; Octane only after isolation passes under it.
- Every critical business flow needs tests (billing, payment allocation, suspension/reactivation, tenant isolation).

## Configuration rule
- Business rules (grace days, billing mode, proration, suspension action, reseller collection mode, SMS schedule, etc.) are never hardcoded. Read them via `SettingsResolver` / policy DTOs; scope precedence connection > customer > package > reseller > pop > zone > branch > tenant > platform default (side scopes router, role, user only where a setting declares them); values are effective-dated. Catalog: docs/09-configuration.md.
- `billing.type`, `billing.cycle`, `billing.mode` are defaults for new connections/customers only; the connection/customer columns are the truth, and changing a live connection goes through an explicit billing conversion.
- Decided: BDT only; users are tenant-scoped; customer wallet and advance are one account; reseller customer payments go to reseller wallet by default (configurable per reseller); PPPoE usernames are tenant-wide unique; recharge payments made while the line is still up (grace/promise) extend from `expires_on`, and after a cut the new period starts from the payment date minus the days the line ran after expiry (served days are never free); financial cutover in migration happens once per tenant, router write-ownership moves in waves.

## Conventions
- UI and messages: Bangla + English (lang files), Bangla numerals/dates optional per tenant.
- Audit log for every change to customer, package, invoice, payment, router.
