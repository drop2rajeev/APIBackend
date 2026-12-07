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

## Run it locally (step by step)

### 1. Install once (Ubuntu / Debian)
```bash
sudo apt install php8.4-cli php8.4-mysql php8.4-pgsql php8.4-mbstring php8.4-xml php8.4-curl php8.4-intl php8.4-zip php8.4-sqlite3 \
                 composer mysql-server nodejs npm
# optional, production-like cache: sudo apt install redis-server php8.4-redis
```
`php8.4-sqlite3` is only for the test suite. Node 20+ is enough.

### 2. Database
```bash
sudo mysql -e "CREATE DATABASE apibackend CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
               CREATE USER 'apibackend'@'localhost' IDENTIFIED BY 'choose-a-password';
               GRANT ALL ON apibackend.* TO 'apibackend'@'localhost';"
```
(PostgreSQL works too: set `DB_CONNECTION=pgsql`.)

### 3. Project
```bash
composer install
cp .env.example .env              # set DB_DATABASE / DB_USERNAME / DB_PASSWORD; APP_URL=http://127.0.0.1:8000
php artisan key:generate
php artisan passport:keys         # OAuth signing keys (storage/oauth-*.key, never committed)
php artisan migrate --seed        # schema + the two settings rows (APP_SETTINGS, LOGIN) + the upkeep crons
npm install && npm run build      # admin panel CSS / JS
```
Local defaults need nothing else: cache, queue and sessions use the database, and mail is written to `storage/logs/laravel.log` (`MAIL_MAILER=log`).

### 4. First super admin (there is no admin registration)
```bash
php artisan admin:create you@example.com "Your Name" --phone=+919876543210   # asks for a password: 12+ chars, upper + lower case, number, symbol
php artisan admin:verify you@example.com                                     # or open the verification link from the log
```

### 5. Start it — three terminals
| Terminal | Command | Why |
|---|---|---|
| 1 | `php artisan serve` | web server → **http://127.0.0.1:8000/admin** |
| 2 | `php artisan queue:work --queue=critical,notifications,default,reports,long --timeout=3600` | sends emails / OTPs / push, runs "Run now" and panel commands |
| 3 | `php artisan schedule:work` | fires the crons registered in Admin → Cron jobs (servers use one crontab line instead, see `Document/03` §8.3) |

After changing PHP code, restart terminal 2 (`Ctrl+C`, start again, or `php artisan queue:restart`): a worker keeps the old code in memory. After changing `.env`, run `php artisan config:clear`.

### 6. Try it
- **Sign in** at `/admin/login`. Forgot password, verification and every email land in `storage/logs/laravel.log` (follow it live with `php artisan pail` or `tail -f storage/logs/laravel.log`).
- **OTP sign-in:** Admin → System Config → `LOGIN` → set `otp.admin.email` (and / or `sms`) to `true`. For SMS locally, in `APP_SETTINGS` set `sms.enabled: true`, `sms.provider: "log"`: the code is written to the log as `SMS to +91…`. Every email / SMS / push is also a row in the `notifications` table (`queued` → `sent` / `failed`, the code masked). To receive dev mail in a real inbox, set `MAIL_TEST_TO` (every non-production email goes only there). The admin needs a phone (`--phone` above).
- **Dangerous actions** (settings, maintenance, apps, Run now …) ask for your password again, valid 15 minutes.
- **API token** (for the Vue app): Admin → Apps → register a *password* app, copy the secret (shown once), then `POST /oauth/token` with `grant_type=password`, `client_id`, `client_secret`, `username`, `password`.
- **Maintenance:** Admin → Maintenance switches the API to 503 for every app not allowed; the admin panel never goes down.

### 7. Start over / test
```bash
php artisan migrate:fresh --seed   # wipes every table, then step 4 again
php artisan test                   # unit + feature tests (needs php8.4-sqlite3)
vendor/bin/pint --test             # code style (project rules in pint.json)
composer audit && npm audit        # known-vulnerability check, both must report 0
```
Screenshots of the end-to-end checks are in `tests/super-admin/`.

### Troubleshooting
| You see | Do |
|---|---|
| "Too many attempts. Please wait N seconds" | Rate limit (5 sign-ins / minute per IP, 5 wrong passwords lock that email 15 min). Wait, it clears itself. |
| "Your session expired. Please try again." | The form was open longer than `SESSION_LIFETIME`; submit again. |
| Email / OTP never arrives, "Run now" stays *queued* | The worker (terminal 2) is not running, or runs old code: restart it. |
| A cron never runs | The scheduler (terminal 3) is not running, or the cron is paused. |
| Social login / push / Twilio buttons missing | They appear only when switched on in System Config **and** their secret is in `.env` (keys below). |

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
