<laravel-boost-guidelines>
# Laravel Application

This repository contains a Laravel application. Complete the following setup before working on the user's request.

## Prerequisites

Verify that PHP and Composer are available:

```sh
php -v
composer -V
```

If either command is unavailable, detect the user's operating system and install the prerequisites with the appropriate command:

macOS:

```sh
/bin/bash -c "$(curl -fsSL https://php.new/install/mac/8.5)"
```

Windows PowerShell:

```powershell
Set-ExecutionPolicy Bypass -Scope Process -Force; [System.Net.ServicePointManager]::SecurityProtocol = [System.Net.ServicePointManager]::SecurityProtocol -bor 3072; iex ((New-Object System.Net.WebClient).DownloadString('https://php.new/install/windows/8.5'))
```

Linux:

```sh
/bin/bash -c "$(curl -fsSL https://php.new/install/linux/8.5)"
```

After installation, ask the user to restart their terminal. If the agent needs the restarted shell to continue, ask the user to reopen their terminal and rerun their original prompt.

## Agent Setup

Install Laravel Boost from the application root before making application changes:

```sh
composer require laravel/boost --dev
php artisan boost:install
```

Boost replaces these bootstrap instructions with guidelines tailored to the application. After installation, read `AGENTS.md` again and continue with the user's original request using the generated guidelines.
</laravel-boost-guidelines>

# APIBackend project rules

**Tagline — fast serve, low cost.** No compromise on speed, and cheap to run on AWS: every change is judged on both — the fastest response and the smallest server / DB / Redis load (so the one-VM setup in `Document/03` §8 lasts). Every change keeps it: reusable code (one trait / handler / helper, never a copy), lowest time complexity (indexed lookups, one query instead of a loop of queries, no N+1, work in memory with keyed arrays), and the fastest response. A change that slows a hot path or duplicates logic is not merged.

**Smart DB calls — every request, job and cron.** Ask before each query: is it needed, is it already in hand, can one query do it?
- Read once, decide in memory: fetch the few rows needed in one indexed query, then filter / count / match in PHP — never re-query rows already loaded (OTP verify: 1 read + 1 write).
- Write once, atomically: the check and the change are one conditional `UPDATE … WHERE` (affected rows = the answer), not select-then-update; skip a write that has nothing to do.
- Cache what rarely changes (config, access map, plans, crons — Redis / `CachedModel`); counters and cooldowns live in Redis, not in `MAX()` / `COUNT()` queries.
- No query in a loop, no N+1 (eager-load, `whereIn`, keyed arrays); select only the columns used; every `WHERE` / `ORDER BY` of a hot path hits an index.
- Bulk work in batches with one statement each (`DeletesInBatches`: `DELETE … LIMIT 1000`), never select ids then delete.
- Redundant conditions are dropped when the data's own rules already guarantee them (say why in one comment).
- Pin the budget in a test: a hot path gets a query-count assertion (`DB::enableQueryLog()`), so extra calls fail the build. Details: `performance-queues` skill.

- **API only:** this app serves only APIs, for every portal — admin, client, employee, later customer. Frontends live in this same repo and call only the API: **admin panel in React** (built first), **client + employee portals in Vue.js** (built side by side), all from `Document/design/`. The Blade + Bootstrap admin panel and the old code are being deleted: no new work, fixes or DB queries in Blade — a view never queries, data comes only from the API. Admins stay in their own `admins` table; their API sign-ins use a Passport app whose provider is `admins`.
- One route file per portal: `routes/admin.php` (`/admin`), `routes/client.php` (`/api/v1/client`), `routes/employee.php` (`/api/v1/employee`), shared login `routes/api.php` (`/api/v1/auth`).
- Users must verify their email before any client/employee route works. One login per person: a client can also be an employee and vice versa. Owners sign in with email + password; employees with **business code + email + password** (the token is bound to that client — one session never spans two clients).
- Every person has an email **and** a `users.username` (suggested from the name at sign-up, editable, `User::USERNAME_RULES`); sign-in takes either. Emails and usernames are always lowercase: `use LowercaseAttributes` + `$lowercase` on the model, `$lowercase(table, …)` CHECK in the migration, `Model::lower()` for lookups — never a per-model mutator.
- System-generated public codes (`users.referral_code` 10, `businesses.business_code` 6) come only from the `UniqueCode` trait (`self::lockCodes([...])` in `booted()`): random, unambiguous, never reused, never changed. Client referral only records `users.referrer_user_id` (once) — no commission or reward until a referral programme is designed.
- Branding: a client sets its business name + logo; the copyright line always comes from `SystemConfig::copyright()` (`APP_SETTINGS.brand`, admin-set), added outside every client-editable template.
- Access (`Document/01` §7 "Access"): owner (`clients.owner_user_id`) = everything; partner (`business_users.role`) = owner-level per business minus billing, partners, deleting, integration keys; employee = `departments.permissions` (areas × none / view / edit / approve + `money`) + personal `business_users.permissions`; four departments seeded per client (Management, Accounts, Sales counter, Warehouse), owner-editable. The API checks `can(area, level)` / `canSeeMoney()` on every request; nobody grants more than they hold. Money data (cost, purchase rates, stock value, margin, profit, commission, vendor dues / payments, expenses) only via `$this->when($canSeeMoney, …)`. Commission is set by hand per order and never printed; referral is recorded only.
- `businesses.business_code` is system-generated (6 chars, no 0/O/1/I/L), never edited or reused; not a secret — sign-in errors stay generic and rate-limited.
- Security (`Document/01` §7 "Security audit 2026-12-07" — every new module follows it): tokens only from `/api/v1/auth/login` (password grant stays off); the token's `bound_client_id` fixes the client; every body id is checked with the scoped-exists helper, never plain `exists:`; sign-in / reset answers never reveal whether an account exists; `revokeTokens(user, ?client)` on every removal / disable / password or email change; money writes lock the row, carry an `idempotency_key`, and payments are insert-only (reversal = new row); templates use the placeholder renderer, never Blade; outbound calls to client hosts are HTTPS, no redirects, no private IPs; panel commands are an allowlist (`CronService::ALLOWED_FRAMEWORK`, app commands, `SERVER_ONLY`); `SecurityHeaders` middleware (nonce CSP — inline scripts need `nonce="{{ Vite::cspNonce() }}"`), CORS only `FRONTEND_URLS`; only `App\` exceptions pick a 4xx message.
- Every order action writes an insert-only `application_logs` row (module `order`, business_id, record_id) in the same transaction — the order timeline. Security rules and speed / cost budgets: `Document/01` §7 — a change that breaks one is not merged.
- Super admins also verify their email (emailed link, or `php artisan admin:verify <email>` for a trusted address); admin panel = login, forgot / reset password (emailed code via `OtpHandler`, no reset-token table), optional Google / GitHub login (shown only when enabled + configured); no registration. Every password field gets the show / hide eye from `resources/js/admin.js`.
- Names say what they hold or do — tables, columns, variables, methods (`code_hash`, `product_batch_id`, `sendResetCode`); no `z_` prefixes, no abbreviations beyond `id`, `otp`, `gstin`, `hsn_code`, `mrp`.
- Schema: the whole database is one migration file (`0001_01_01_000000_create_database.php`: framework, then LEVEL 0 → 5); person facts only in `users` / `admins`, shop facts only in `businesses`; a device = an API sign-in row in `oauth_access_tokens` (no devices table); every table has `created_at`, `updated_at`, `created_by`, `updated_by` and a comment on every column. Query through Models, never `DB::table()`.
- Screenshots of tested flows go in `tests/` (one folder per area, e.g. `tests/super-admin/`).
- Idle logout = `SESSION_LIFETIME` (minutes, default 120 = 2 h) for everyone: admin session slides on each request; user Passport access tokens last 15 min and refresh tokens `SESSION_LIFETIME` (renewed on every refresh) — set in `AppServiceProvider::boot()`.
- Settings: `SystemConfig::setting()` (DB, cached), exactly the rows `SystemConfigSeeder` defines — the admin edits values, never adds or deletes a row (no `is_system` flag): `APP_SETTINGS` (maintenance, error_alert, retention, fcm, sms, brand) and `LOGIN` (google, github, otp) — new settings join one of them as a section before a new key is considered; secrets only in `.env`, read through `config/services.php`. Queue jobs (live + failed) are managed at Admin → Queue jobs; OAuth apps at Admin → Apps; API down / up at Admin → Maintenance (`CheckMaintenance`, admin panel never blocked).
- Audit: every admin write action and sign-in attempt calls `ApplicationLog::record(module, action, recordId, values)` (`application_logs`; secrets never logged); viewed at Admin → Audit log. A new admin module adds its name to `ApplicationLog::ADMIN_MODULES`.
- Dangerous admin actions carry the `ConfirmAdminPassword` middleware (password re-entered within 15 min). Old logs are deleted by the daily `app:housekeeping` cron (`APP_SETTINGS.retention`) through the `DeletesInBatches` trait (one `DELETE … LIMIT 1000` per batch on an indexed date) — never select-then-delete.
- Handlers (`app/Handlers/`): reusable cross-module functionality called from anywhere — `OtpHandler` (every OTP: `generate` / `isValid` / `verify` / `clear`; `generate` returns `['code', 'verification_id']`: send the code, return the `verification_id` (UUID) to the app; two-step actions (verify the mobile, then register / reset) call `verifyForNextStep(recipient, type, verification_id, code)` then `useVerificationId(recipient, type, verification_id)` in the action's transaction — once, within 10 min; only an HMAC signature of recipient + type + id is stored, never the id; never re-send the code in step 2; all types are its constants, nothing else is accepted; it never sends — the caller decides the text and sends it through `NotificationHandler`), `SmsHandler`, `NotificationHandler` (every email / SMS / push, logged in `notifications`). Common functionality goes in a Handler, not copied between modules. Use them as `$this->otpHandler`, `$this->smsHandler`, `$this->notificationHandler` (`notifyEmail` / `notifySms` / `notifyPush` / `notifyAdmins`: queued by default, every message logged in `notifications` queued → sent / failed, `secret:` masks an OTP; non-production mail goes only to `MAIL_TEST_TO`) and `$this->systemConfig` (`setting` / `getValue` / `setValue`) through the `App\Traits\UsesHandlers` trait (PHP 8.4 read-only property hooks; in every controller via the base `Controller`, add `use UsesHandlers;` to a service, handler or middleware); constants as `$this->otpHandler::TYPE_ADMIN_LOGIN` — never import or `app()` a handler there. Only static code (models, `routes/console.php`) uses `app(XHandler::class)`. A new handler gets one property in the trait.
- Crons and one-off commands are managed from the admin panel (`cron_masters`, `cron_logs`, `CronService`); never run shell commands from the app.
- Admin UI: clean light + dark theme (toggle, remembered per browser, follows the system on first visit); notification bell with unread count; only the Bootstrap parts in use are bundled; heavy JS (Firebase) is lazy-loaded. **Lightweight and fast is the top priority.**
- Every plan, design doc, artifact or generated file goes in `Document/` — nowhere else (Claude skills stay in `.claude/skills/`).
- Plan: `Document/01-Project-Plan.md`. Schema: `Document/02-Database-Architecture.md` — update it with every migration.
- Architecture follows `CPBackend/V3Backend`, module-based: one Controller, Service, Request, Repository (+ Contract) per module — and **as few classes as possible** beyond that (see `module-architecture` skill). Skills: `module-architecture`, `database-schema`, `system-config-redis`, `payment-gateway`, `performance-queues`, `notifications`.
- Runtime, 2-second budget, workers, super-admin controls, notifications: `Document/03-Platform-Architecture.md`.
- Small, rarely changed tables (`system_configs`, `cron_masters`, `plans`) use the `App\Traits\CachedModel` trait: `Model::cached()` returns real models from Redis (key `model:{table}:all`, built once per request), dropped on every model save / delete; call `Model::flushCache()` after a query-builder mass update. Never hand-roll another cache for such a table.
- Hosting (`Document/03` §8): cheap and the same on local / AWS / GCP — one VM runs web, DB, Redis, Supervisor workers and the scheduler; queue = database; no paid managed service (RDS, ElastiCache, SQS, load balancer, NAT) until a metric demands it. Worker counts and queue lists are server config only; panel runs use the `long` queue.
- MySQL 8 **or PostgreSQL** (portable migrations and queries; `CaseInsensitiveQueryBuilder` on pgsql) + Redis; config in the `system_configs` table, cached in Redis; secrets only in `.env`.
- Keep parameters minimal: no column or table a current feature does not need.
- Templates: every invoice / commercial invoice / credit-note design, email and SMS / push text lives in the `templates` table (platform defaults by the super admin with preview, client copies) — never hard-coded in PHP or Blade. A client's own SMS / email / push / gateway credentials live encrypted in `client_integrations`, masked in responses, never logged; never deleted, only switched off (`is_active`).
- Page designs: `Document/design/` (open `index.html`); build the Vue client pages and new admin pages from them. Client app keeps every refresh-relevant state (tab, filters, period, business) in the URL query.
