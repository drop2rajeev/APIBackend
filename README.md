# APIBackend

Multi-tenant **SaaS backend for small businesses** — medicine stores, general stores, electrical, furniture and tea shops. It covers procurement, stock per warehouse, low-stock warnings, sales, GST and commercial invoices, expenses, real product cost and margin, and referrer commissions.

- **Super admin panel** — server-rendered (Blade + Bootstrap) at `/admin`, light and dark theme.
- **Client and employee portals** — REST APIs (`/api/v1/...`) consumed by a separate Vue.js app.
- Built to stay **lightweight and fast** (every response ≤ 2 s worst case) and to last 20 years.

> Detailed design lives in [`Document/`](Document): [project plan](Document/01-Project-Plan.md) · [database architecture](Document/02-Database-Architecture.md) (generated from the live schema) · [platform architecture](Document/03-Platform-Architecture.md) (runtime, workers, notifications, admin controls).

---

## Who uses it

```
Super admin (admins)          the platform owner — /admin web panel
└── User (users)              one login per person, email must be verified
    ├── owns ──► Client       the paying account (one per user)
    │             └── Business ─► warehouses, products, stock, parties, purchases, orders, invoices …
    └── works in ──► other clients' businesses as an employee (role per business)
```

A user can be a client owner **and** an employee elsewhere. Each business has its own subscription (plans: tier × duration, INR).

## Tech stack

| Layer | Choice |
|---|---|
| Framework | Laravel 13 (PHP 8.4), Octane planned for production |
| Database | **MySQL 8 or PostgreSQL** — same migrations and queries (case-insensitive matching on pgsql via `App\Database\CaseInsensitiveQueryBuilder`) |
| Auth | Laravel Passport (OAuth2 apps with `client_id` / `client_secret`), Socialite (Google, GitHub — each switchable), session guard `admin` for the panel |
| Cache / queue | Database drivers now; Redis + Horizon planned |
| Push | Firebase Cloud Messaging (HTTP v1), SDK lazy-loaded in the browser |
| Admin UI | Blade + Bootstrap 5 (only the parts in use) + Vite |

## Requirements

- PHP **8.4** with `pdo_mysql` (or `pdo_pgsql`), `openssl`, `mbstring`
- Composer 2, Node.js 22 + npm
- MySQL 8 or PostgreSQL
- Later for production: Redis (`php8.4-redis`)

## Setup

```bash
composer install
cp .env.example .env              # then fill DB_* (and the optional keys below)
php artisan key:generate
php artisan passport:keys         # OAuth signing keys (storage/oauth-*.key, never committed)
php artisan migrate --seed        # --seed registers the two settings rows (APP_SETTINGS, LOGIN) and the upkeep crons
npm install && npm run build

# the first super admin (there is no admin registration)
php artisan admin:create you@example.com "Your Name"     # asks for a strong password
php artisan admin:verify you@example.com                 # or open the emailed verification link
```

Then open **`/admin/login`**.

## Running

| What | Command |
|---|---|
| Web server (dev) | `php artisan serve` |
| Assets (dev) | `npm run dev` (or `npm run build` once) |
| Queue worker — required for notifications, error alerts and admin "Run now" | `php artisan queue:work --queue=critical,notifications,default,reports,long --timeout=3600` (local: one worker for all queues; servers: §8.3 of `Document/03`) |
| Scheduler — required for crons registered in the admin panel | server cron: `* * * * * cd /path/to/APIBackend && php artisan schedule:run` |

## Environment keys

Everything optional defaults to **off**. Non-secret values are **first-run defaults** that `db:seed` copies into the `system_configs` table, where super admins edit them (Admin → System Config). Secrets live only in `.env` (read through `config/services.php`) — never in the database.

| Key | Purpose |
|---|---|
| `DB_CONNECTION` | `mysql` or `pgsql` |
| `SESSION_LIFETIME` | Idle logout in **minutes** (default `120` = 2 h) — admin session, and user refresh tokens (access tokens last 15 min) |
| `GOOGLE_CLIENT_SECRET`, `GITHUB_CLIENT_SECRET` | Social login secrets; client id, redirect URI and on/off are in `LOGIN` (Admin → System Config) |
| `FCM_CREDENTIALS_PATH` | Firebase service-account JSON file outside the repo; web config and on/off are in `APP_SETTINGS.fcm` |
| `TWILIO_SID`, `TWILIO_TOKEN` | SMS via Twilio; provider, sender and on/off are in `APP_SETTINGS.sms` |
| `ERROR_ALERT_ENABLED`, `ERROR_ALERT_ENVIRONMENTS`, `ERROR_ALERT_PLATFORMS`, `ERROR_ALERT_GOOGLE_CHAT_WEBHOOK` | System-error alerts to Google Chat: the webhook is the secret; the rest seeds `APP_SETTINGS.error_alert` once and is the fallback when the DB is down |

The application timezone is fixed in `config/app.php` (`Asia/Kolkata`); the database session follows it.

## Super admin panel (`/admin`)

| Area | What it does |
|---|---|
| Login | Email + password, optional Google / GitHub, specific error messages, 5 attempts / min per action |
| Forgot / reset password | Emailed link (30 min), strong-password rule |
| Email verification | Every admin verifies by link or `php artisan admin:verify` |
| Dashboard | Clients, businesses, users, live subscriptions, plans, apps, system info |
| Notification bell | New client registered, subscription payment received; unread count; push to the admin's devices via FCM |
| Cron jobs | Register crons (daily / weekly / monthly / custom), bulk pause / resume, cron detail (success rate, next runs), all cron logs with filters, run now, re-run any finished log, run any allowed Artisan command (no registration needed), live output, **stop** a running command |
| Queue jobs | Live waiting / delayed / running per queue, delete a waiting job; failed jobs: filters, detail, retry, retry with edited payload (guarded), delete, retry all, delete all |
| Apps (OAuth) | Register password / client-credentials apps, secret shown once, rotate, revoke (signs every user out) / restore, live sessions, users and devices per app |
| Maintenance | API down / up with message, optional end time (comes back by itself), Retry-After, apps that keep working; admin panel never blocked |
| System Config | Edit DB settings (JSON) with validation, add / delete custom keys, refresh cache; env secrets shown only as Set / Not set |
| OTP sign-in | Optional one-time code (default 6 digits, length per use) by email and / or SMS (`LOGIN.otp` per platform), resend after 30 s, any live code works once, codes stored hashed; `OtpHandler` serves every OTP type |
| Security | Lockout after 5 failed sign-ins per email (15 min), password re-confirmation (15 min) before dangerous actions, other sessions logged out on password reset / deactivation |
| Housekeeping | Daily `app:housekeeping` cron: fails stuck runs, deletes old logs per `APP_SETTINGS.retention`; daily `passport:purge` |
| Audit log | Every admin action and sign-in attempt (who, what, old → new, IP), filter by area / action / admin / record / dates |
| Theme | Light / dark toggle, remembered per browser |

Screenshots of every tested flow: [`tests/super-admin/`](tests/super-admin).

## API portals

| Route file | Prefix | Guard |
|---|---|---|
| `routes/api.php` | `/api/v1/auth` | shared sign-up / login / verification (to be built) |
| `routes/client.php` | `/api/v1/client` | Passport token + verified email |
| `routes/employee.php` | `/api/v1/employee` | Passport token + verified email |
| `routes/admin.php` | `/admin` | session guard `admin` |

Every JSON response has the shape `{ "message": "...", "data": ..., "meta"?: {...}, "errors"?: {...} }` (`App\Traits\ApiResponses`). All errors are mapped by `App\Exceptions\ExceptionHandler`, including MySQL and PostgreSQL constraint errors (409 / 422).

## Project structure

```
app/
├── Database/CaseInsensitiveQueryBuilder.php   pgsql: case-insensitive =, IN, LIKE
├── Exceptions/                                ExceptionHandler (responses + Google Chat alerts), CustomValidationException
├── Helpers/AppHelpers.php                     redis_* helpers, mask_sensitive_data, app_trace
├── Http/Controllers/Admin/                    admin panel: auth, dashboard, notifications, crons
├── Http/Middleware/ForceJsonResponse.php      API always answers JSON
├── Models/                                    Eloquent models (no DB::table())
├── Handlers/                                  OtpHandler, SmsHandler, NotificationHandler — used as $this->otpHandler / smsHandler / notificationHandler
├── Services/                                  CronService, JobMonitorService
└── Traits/                                    ApiResponses (JSON responses), UsesHandlers ($this->… handlers), CachedModel (small tables from cache)
database/migrations/2026_12_02_100000_create_application_tables.php   the whole schema, top-down by hierarchy
resources/views/admin/  ·  resources/scss/admin.scss  ·  resources/js/admin.js
routes/  admin.php · api.php · client.php · employee.php · console.php
Document/  project plan, database and platform architecture
```

## Conventions

- **Module-based architecture** (after CPBackend/V3Backend): one Controller, Service and Request per module, and **as few classes as possible**.
- **Eloquent models only**, never `DB::table()`.
- **One migration file** in hierarchy order:
  - every table has `created_at`, `updated_at`, `created_by` and `updated_by`;
  - every table and column has a DB comment;
  - foreign key columns end with the key they point to;
  - dates use `DATETIME`, never `TIMESTAMP` (which ends in 2038).
- **Emails are always lowercase:** a model mutator plus a DB `CHECK` constraint.
- **Snapshots:** orders and purchases freeze party and business details, so reprinted invoices never change.
- **Comments:** one line, only for what the code cannot show.
- **Lightweight first:** no unneeded dependency, heavy JS lazy-loaded, slow work queued.
- Claude Code guidance lives in `CLAUDE.md` and `.claude/skills/`.

## Security notes

- No admin registration: admins are a separate table with a session login, so no API token can reach the panel.
- The admin panel's command runner accepts **registered Artisan commands only**:
  - no shell characters are allowed, and each word is shell-quoted;
  - destructive or never-ending commands (`migrate:fresh`, `db:wipe`, `key:generate`, `down`, `tinker` …) are blocked.
- Secrets (OAuth keys, FCM service account, webhooks) live only in `.env` or outside the repo.

## Testing

```bash
composer test        # PHPUnit (feature tests are added per module)
```

Flow screenshots from headless-Chrome runs are kept in [`tests/super-admin/`](tests/super-admin).
