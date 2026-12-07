# APIBackend — Platform Architecture (runtime, performance, control, notifications)

> Created: 2026-12-02 · Companion to `01-Project-Plan.md` and `02-Database-Architecture.md`
> Goals: lightweight, fast boot, every response ≤ **2 s in the worst case**, maintainable for **20 years**, fully controllable by the super admin.

---

## 1. Runtime: boot once, serve many

| Layer | Choice | Why |
|---|---|---|
| App server | **Laravel Octane + FrankenPHP** (`octane:start --workers=auto --max-requests=1000`), behind nginx; no PHP-FPM | Framework boots once per worker, not per request → ~5–15 ms framework overhead instead of ~40–80 ms, so one small server carries more traffic (lower bill). Single binary, HTTP/2 + HTTP/3, its own TLS. |
| PHP | 8.4, OPcache on, `opcache.validate_timestamps=0` in production, preload | No file stat / recompile per request. |
| Autoload | `composer install --no-dev --classmap-authoritative` | No filesystem lookups for classes. |
| Caches | `php artisan optimize` (config, routes, events) on every deploy | Config and routes loaded from one cached file. |
| Stateless API | No sessions or cookies for API routes; Bearer tokens only | Nothing to read/write per request; scales horizontally. |
| Cache / locks | **Redis** on the same server (`CACHE_STORE=redis`); `database` when Redis is absent (local) | One in-memory hop instead of DB. Needs the `php8.4-redis` extension (not installed yet). |
| Queue | **Database queue** (`QUEUE_CONNECTION=database`) everywhere | No extra service; the panel's Queue jobs page reads it; a job can never be evicted from memory. Plenty for this scale (hundreds of jobs / s); Redis queues only if it is ever outgrown. |
| Database | MySQL 8 (InnoDB) or PostgreSQL — same code and migrations; read replica later (`read`/`write` connections) | Reports can move to the replica without code changes. |

### Octane rules (memory stays clean across requests)
- No request data in static properties or singletons. Tenant context, auth user and per-request caches are bound **scoped** (`$this->app->scoped(...)`) so Octane resets them per request.
- No unbounded in-memory arrays; `--max-requests` recycles a worker as a safety net.
- Services are stateless; configuration comes from `SystemConfig` (Redis), never cached in a static after boot.

### Keep it lightweight
- Only API routes; remove the `web` session middleware group from API paths.
- Every package must earn its place: no admin-panel packages, no frontend tooling in this repo.
- Each module is a vertical slice (Controller/Service/Repository/Request) with no hidden cross-module queries, so any module can be removed or extracted later.

---

## 2. The 2-second budget

### Rule: the request does only DB + Redis work; everything else goes to a worker
| Work | Where it runs |
|---|---|
| Validation, business rules, DB writes, Redis reads | In the request |
| Email, Push, WhatsApp, SMS | `notifications` queue |
| Gateway webhook processing, subscription activation | `critical` queue (webhook endpoint only verifies + enqueues, answers 200 fast) |
| Invoice / commercial invoice PDF | `default` queue → file path saved → push notification "Invoice ready" (or generated on first download if < 1 s); dompdf with remote loading, PHP and JS off, chroot to an empty folder; template HTML cleaned by a `symfony/html-sanitizer` allowlist (no `url()`, no `position`), platform copyright appended after cleaning |
| Excel/CSV exports, large reports | `reports` queue → notification with download link |
| Daily summaries, low-stock / expiry scan, subscription reminders, data purge | Scheduler → jobs |

### Hard limits inside a request
| Guard | Setting |
|---|---|
| DB statement timeout | MySQL `SET SESSION max_execution_time = 1500` (SELECTs); pgsql `SET statement_timeout = 1500` — on connect |
| Outbound HTTP inside a request (rare) | `Http::timeout(1)->connectTimeout(0.5)`, no retries in-request |
| Lists | pagination mandatory, `per_page ≤ 100`; cursor pagination for ledgers (stock movements, payments, notifications) |
| Dashboards | read pre-computed daily summary rows (built by scheduled jobs), never full-table aggregation |
| Slow request log | middleware logs any request > 1000 ms (route, ms, query count) → fixed before it reaches 2 s |
| Query budget | target 1–3 queries per request (auth/tenant/config/subscription from Redis) |

### Workers (plain `queue:work` under Supervisor — no Horizon, no paid queue service)
| Queue | Priority | Examples |
|---|---|---|
| `critical` | 1 | payment webhooks, subscription activation |
| `notifications` | 2 | email, push, WhatsApp, SMS, OTP delivery, error alerts |
| `default` | 3 | PDFs, stock recalculation |
| `reports` | 4 | exports, large reports |
| `long` | own worker | panel "Run now" / any command (up to 1 h) |

- How many workers and which queues each one serves is **only server config** (Supervisor `numprocs` + `--queue=` list, §8.3): same code on a 2 GB box (1 + 1 workers) or a large one (6 + 2). Monitoring is the panel's Queue jobs page.
- Every job: `$tries`, `backoff()` (e.g. 10 s, 60 s, 300 s), `$timeout`, idempotent (safe to run twice), `ShouldBeUnique` where duplicates hurt (payments).
- Jobs dispatched inside a DB transaction use `->afterCommit()`.

---

## 3. Super admin control panel

All from the panel (no server shell needed), all audited in `application_logs`.

### 3.0 Audit trail (built 2026-12-07)
Admin panel → **Audit log** (`/admin/audit-log`), model `ApplicationLog::record()`; filters: area, action, admin, record #, dates; 25 per page, newest first. Cron detail and config edit pages link to their own trail.
| Area (`module_name`) | Actions |
|---|---|
| `admin_auth` | login (password / google / github), login_failed (no_account / wrong_password / inactive), logout, reset_link_requested, password_reset, email_verified |
| `system_config` | created, updated (changed paths only, `(description)` for the description), cache_refreshed, deleted |
| `maintenance` | switched_on, switched_off (changed paths only) |
| `oauth_app` | created, updated, secret_rotated, revoked (tokens revoked), restored — app UUID in the values |
| `cron` | created, updated (changed fields), paused, resumed, bulk_paused, bulk_resumed, deleted |
| `cron_run` | run_now, command_run, rerun (rerun_of), stopped |
| `queue_job` | waiting_deleted, retried, retried_edited (payload), failed_deleted, retried_all, flushed_all (count) |
| `admin_device` | push_enabled |
Updates store **only what changed**, one entry per field path: `"changes": {"web.appId": {"old": "", "new": "A"}}` (`ApplicationLog::changes()` for arrays, `ApplicationLog::diff()` for a saved model, JSON columns compared inside); the page shows `web.appId "" → "A"`. Created / deleted entries keep the full snapshot. Never logged: passwords, secrets, tokens. An audit write that fails is reported but does not undo the action.

### 3.1 Application down / up (maintenance) — built 2026-12-07
Admin panel → **Maintenance** (`/admin/maintenance`), `MaintenanceController`, middleware `CheckMaintenance` (API group + Passport `/oauth/*` routes via `config/passport.php`).
- `APP_SETTINGS.maintenance`: `{ enabled, message, retry_after, ends_at, allow_app_ids: [] }` (the Maintenance page replaces only this section, read fresh from the DB).
- `CheckMaintenance` middleware (first in the API stack) reads it from Redis (one GET). When enabled → **503** `{ message, data: { retry_after, ends_at } }` for every API request except allowed OAuth apps. The super admin web panel (`/admin`, session guard `admin`) is never blocked, so it can always switch maintenance off.
- Optional `ends_at` → maintenance ends by itself: the middleware ignores a passed `ends_at` (no scheduler needed). `Retry-After` = `retry_after`, else the seconds left until `ends_at`.
- Allowed apps: a bearer-token request is matched by its validated token's client (passport guard, resolved only while maintenance is on); a token request (`/oauth/token`, login) by its `client_id` input.
- Finer switches without full downtime:
  | Scope | How |
  |---|---|
  | One client | `clients.status = suspended` (402/403 on their requests) |
  | One application | revoke its OAuth client (all its tokens stop working) |
  | One feature / module | `FEATURE_FLAGS` config key, checked by a `feature:{name}` middleware |

### 3.2 Register / manage applications (OAuth clients) — built 2026-12-07
Admin panel → **Apps (OAuth)** (`/admin/apps`), `AppClientController` on Passport's `oauth_clients` (no extra table). Password grant is switched on in `AppServiceProvider` (off by default since Passport 13). Not built yet: owner client.
| Action | Notes |
|---|---|
| Register app | name, grant type (`password` for apps where users log in, `client_credentials` for server-to-server), confidential yes/no, optional owner client (a client's own custom software) |
| Show credentials | `client_id` always; `client_secret` **only once** at create / rotate (stored hashed) |
| Rotate secret | new secret, old one stops working |
| Revoke / restore | revoke also revokes its access + refresh tokens; restore does not bring tokens back (users log in again) |
| List & usage | live sessions (access token or its refresh token still valid), distinct users and devices per app — one grouped query |
No app can call the API without a client the super admin created → "no app without our permission".

### 3.3 System config (built 2026-12-02, V3 SystemConfig pattern)
Admin panel → **System Config** (`/admin/system-config`), table `system_configs`, model `App\Models\SystemConfig`.
- **Read:** `SystemConfig::setting('KEY', 'dot.path', $default)` / `getValue('KEY')` — served by the `CachedModel` trait (24 h, dropped on every save).
- **Small-table cache (`App\Traits\CachedModel`):** `system_configs`, `cron_masters`, `plans` read through `Model::cached()` — one Redis read and one hydrate per request, 0 DB queries while warm (measured ≈0.03 ms per `setting()` call vs ≈0.24 ms for one DB query); dropped on model save / delete, `flushCache()` after mass updates.
- **Seed:** `php artisan db:seed` → `SystemConfigSeeder` (V3 style: method map, pick configs interactively, `--no-interaction` = all). Env values are first-run defaults; a value already stored (changed in the panel) is kept on re-seed.
- **Two seeded rows (system, cannot be deleted), merged 2026-12-07 to keep the app easy to follow:**
  | Key | Sections |
  |---|---|
  | `APP_SETTINGS` | `maintenance`, `error_alert` (on/off, environments, platforms, throttling), `retention` (days per log), `fcm` (on/off, public web config), `sms` (on/off, provider, sender) |
  | `LOGIN` | `google`, `github` (on/off, client id, redirect URI), `otp` (`admin` / `user`: email, sms) |
  Read with a dot path: `SystemConfig::setting('APP_SETTINGS', 'maintenance.enabled')`. The seeder deletes the older separate keys (ERROR_ALERT, MAINTENANCE, RETENTION, FCM, SMS, SOCIAL_LOGIN, OTP).
- **Secrets never in the DB:** `.env` read through Laravel's standard `config/services.php` (`error_alert.google_chat_webhook`, `google` / `github` `client_secret`, `fcm.credentials_path`, `twilio.sid` / `token`); `config/system_config.php` was removed. The edit page lists each env name only as *Set / Not set* (`SystemConfigController::SECRETS`).
- **Panel:** list, add (UPPER_SNAKE key + JSON), edit JSON (validated), refresh cache from DB, delete non-system keys.
- Error alerts fall back to `config/services.php` env values when the DB itself cannot be read, so an outage still alerts.

### 3.4 Cron jobs and commands (built 2026-12-02, modelled on V3Backend's CronMaster)
Admin panel → **Cron jobs** (`/admin/crons`), tables `cron_masters` + `cron_logs`, one `CronService`. Pages: list (bulk pause / resume), **cron detail** (success rate, averages, next 5 runs, run history), **cron logs, two ways**: *By cron* (every master cron with its totals → "View logs" shows only that cron's runs, plus an ad-hoc row) and *All runs* (filters: cron / ad-hoc, status, trigger, dates, command search; status counts); each cron in the list also has a **Logs** button, **run page** (live output, Stop).
- **Register a cron:** name, Artisan command, frequency (daily / weekly / monthly at a time, or a custom 5-field expression), skip-overlap, run in background, one-time. Pause / resume / edit / delete; run totals and average duration per cron.
- **Scheduler:** `routes/console.php` registers every active row with Laravel's scheduler (`CronMaster::cached()`, dropped on any change), so a new cron needs no deploy. Overlap lock = 2× the cron's own interval (a crashed run cannot block an every-5-minutes cron for a day). Output is stored per run.
- **Register form** opens from "+ Add new cron" (and on Edit / validation errors).
- **Re-run** from any finished log (all logs, run page, cron detail, recent runs): queues the logged command again as a new manual run, linked to its cron while that cron still exists. Ad-hoc commands need no registration and run in every environment.
- **Run now / run any command:** queued; the worker starts a separate `php artisan` process **without a shell** (argument array), stores its PID, saves output every second (live on the run page) and peak memory. **Stop** = SIGTERM, then SIGKILL after 5 s; a queued run is simply cancelled (V3 stopRunLog). Long commands need a worker with a large `--timeout`.
- **Safety:** only registered Artisan commands; characters limited to letters, digits, spaces and `: _ - . = , / @ % +` (no shell chaining); each word is shell-quoted when the scheduler builds the command line; destructive / never-ending commands are blocked (`migrate:fresh`, `db:wipe`, `key:generate`, `down`, `tinker`, `queue:work` …).
- **Hardened 2026-12-07 (review):** blocked also `config:show`, `env`, `passport:install`, `passport:client`, `schema:dump`, `vendor:publish`, `storage:unlink`, families `make:` `install:` `stub:` `lang:` `boost:`, and the options `--path --realpath --database --env --seed --seeder --prune` (they reach other files, databases or print secrets); `passport:purge` is not offered (housekeeping purges tokens). The worker claims a run atomically (`queued → running` in one UPDATE, so Cancel can't be lost); **Stop** only marks the row, and the worker that owns the process stops it (SIGTERM, SIGKILL after 5 s) — no signal or sleep in the web request; the scheduler hook closes only its own `schedule` log; run totals are one atomic UPDATE.
- **Worker timeout:** panel runs are queued closures, so the worker's `--timeout` caps them (default 60 s kills longer runs and orphans the child): run it with `--timeout` above the longest command, e.g. 3600.
- **Server:** one cron entry `* * * * * cd <app> && php artisan schedule:run` + a queue worker.

### 3.5 Queue jobs (built 2026-12-02, V3 JobMonitor on the database queue)
Admin panel → **Queue jobs** (`/admin/jobs`), `JobMonitorService`, models `QueueJob` (`jobs`) and `FailedJob` (`failed_jobs`).
- **Live:** waiting / delayed / running per queue (one grouped query), jobs list per queue, **delete a waiting job**.
- **Failed:** stats + filters (queue, job class, dates), detail (exception, payload), **retry**, **retry with an edited payload**, **delete**, **retry all**, **delete all** — same semantics as `queue:retry` / `queue:forget` / `queue:flush`.
- **Edited payload guard (stricter than V3):** valid JSON, structural keys kept, job class unchanged, and **no PHP class that the original serialized command did not already contain** (blocks object-injection gadget chains).
- Retry is forget-then-push in one transaction (a double click or a second admin gets "already retried"); **Retry all** handles the oldest 200 per click (2 s rule).

### 3.5a Admin session security (2026-12-07)
- `auth.session` on every panel page: a password reset logs out every other session of that admin.
- The `admins` auth provider (`active-admins`, `AppServiceProvider`) resolves only `is_active = true`, and deactivating (or deleting) an admin through the model deletes their `sessions` rows at once (`Admin::endSessions()`, model `AdminSession`), so a later reactivation never revives an old session. Found in the 2026-12-07 end-to-end run.
- Rate-limited (429) or expired (419) panel forms go back to the same page with "Too many attempts. Please wait N seconds" / "Your session expired" and the typed input (never passwords or codes) instead of a bare error page (`ExceptionHandler::render`); the API keeps its JSON 429.
- New OAuth client secrets are rendered straight into the response, never flashed into the (database) session store.
- Maintenance: `client_id` is trusted only on `passport.token` (Passport authenticates that client next); every other request needs a valid bearer token of an allowed app.
- pgsql: `CaseInsensitiveQueryBuilder` leaves `id`, `key`, `queue`, `client_id`, `config_key` exact so sessions / cache / jobs / OAuth lookups keep their index.

- **Login lockout:** 5 failed sign-ins per email lock that email for 15 min (any IP), on top of the per-IP route throttle; logged as `login_locked`.
- **Password confirmation (`ConfirmAdminPassword`):** re-enter the password, valid 15 min, before: system config add / save / delete, maintenance save, app register / rotate / revoke / restore, cron add / edit / run now / re-run, run a command, retry a failed job with an edited payload, delete all failed jobs. Afterwards the admin returns to the page they were on and repeats the action.

### 3.5b Housekeeping and retention (2026-12-07)
`php artisan app:housekeeping` (`CronService::housekeeping()`), seeded as a daily cron at 03:15 (it also deletes dead API sign-ins, replacing `passport:purge`, which needs the auth-code table this app does not create):
- Fails runs whose worker died: a manual run writes a heartbeat every second (output + `updated_at`), so `running` with no heartbeat for 5 min → failed; a scheduled run → failed after 24 h.
- Deletes, in batches of 1000, rows older than `APP_SETTINGS.retention` (days): `cron_logs_days` 90, `failed_jobs_days` 30, `notifications_days` 180, `audit_days` 365 (admin-panel audit areas only).

### 3.5c One-time codes (OTP) and SMS — Handlers (2026-12-07)
`app/Handlers/` holds reusable, cross-module functionality any module calls directly (no Service / Repository around it), reached without imports through the `UsesHandlers` trait: `$this->otpHandler->generate(...)`, `$this->smsHandler->send(...)`, `$this->notificationHandler->notifyEmail(...)`, `$this->systemConfig->setting(...)`, constants as `$this->otpHandler::TYPE_ADMIN_LOGIN`:
- **`OtpHandler`** — every OTP in the app; generation and checking only, never sending. Types are constants (`TYPE_ADMIN_LOGIN`, `TYPE_ADMIN_RESET_PASSWORD`, `TYPE_USER_LOGIN`, `TYPE_VERIFY_EMAIL`, `TYPE_VERIFY_PHONE`, `TYPE_RESET_PASSWORD`, `TYPE_CONFIRM_ACTION`; list `TYPES`). `generate(recipient, type, length = 6, expiryMinutes = 5)` returns the code after the 30-second resend and 10-per-hour limits; `isValid(...)` checks without using it; `verify(..., clear: true)` uses it and clears every live code of that recipient + type; `clear(...)`; `secondsUntilNextOtp(...)`. `generate(...)` returns `['code' => …, 'verification_id' => UUID]`: the caller sends the code and returns the id to the app with `try_after_seconds` (resend gives a new id). **Two-step actions** (send → verify → act, e.g. sign-up: verify mobile, then register; forgot password → new password): step 1 `verifyForNextStep(recipient, type, verification_id, code)` — the code verifies only its own id, then is used up (`verified_at`); step 2 `useVerificationId(recipient, type, verification_id)` — true once, within `VERIFICATION_MINUTES` (10) of `verified_at`, only for the same recipient + type, one atomic UPDATE (two simultaneous submits: one wins). A one-step `verify()` spends the id too. Only `otps.verification_signature` (HMAC of recipient + type + id with the app key, unique index) is stored, so a leaked table gives no usable id; call step 2 inside the action's DB transaction so a failed action keeps the id usable. Five wrong codes clear them all. Codes are stored hashed (`otps.code_hash`), compared in constant time (`hash_equals`). **DB budget (tested):** send = 1 insert; verify = 1 read of the live codes (a handful, on the `recipient, type, expires_at` index) + 1 update (another only when older live codes exist); step 2 = 1 update; resend countdown = 0 (the Redis cooldown key holds its end time); cleanup = 1 `DELETE … LIMIT 1000` per batch on `created_at` (a row older than the retention is always dead, since no code lives longer than a day). The caller writes the message and sends it with `NotificationHandler` (`secret: $otp` masks it in the log).
  - Length per call: `send($owner, $type, $channel, $length = 6)`, 4–10 digits (e.g. 6 for login, 8 for a password step); `verify()` needs no length. Valid 5 min; a new code only after **30 s** (atomic cache gate + countdown on the button); **any live code** of the type works, once — using one voids the others; 5 wrong codes void all live codes.
  - Stored only as HMAC-SHA256 (app key, bound to owner + type) in `otps`; delivery is queued on `notifications` with the code **encrypted** in the job payload.
  - Channels: `verify_email` → email, `verify_phone` → SMS (only after the email is verified), `login` → `LOGIN.otp` per platform (`otp.admin`, `otp.user`: email / sms on or off); SMS only when `APP_SETTINGS.sms` is ready and the owner has a phone.
- **Cleanup:** `php artisan otp:cleanup` (`OtpHandler::cleanup()`), seeded as a daily cron at 03:20, deletes codes older than `APP_SETTINGS.retention.otps_days` (default 10) that are expired or used, 1000 per batch.
- **`NotificationHandler`** — `notifyEmail(subject, to, body, cc, bcc, from, emailType, replace, attachments, async, event, secret)`, `notifySms(to, message, …)`, `notifyPush(title, body, adminIds, data, link, …)`, `notifyAdmins(...)`. Default = queue: a `notifications` row is written at once (`queued`, one per admin for push), the encrypted job runs after commit on the `notifications` queue and turns that same row into `sent` / `failed` (attempt count, provider, error); `notify()` does the same synchronously. `secret:` (an OTP) is masked in the row, so a code is never readable in `notifications`, `jobs` or `failed_jobs`. Outside production every email goes only to `MAIL_TEST_TO`.
- **`SmsHandler`** — one SMS through the `APP_SETTINGS.sms` provider: `log` (development only, refused in production) or `twilio` (`TWILIO_SID` / `TWILIO_TOKEN` in env, sender in `APP_SETTINGS.sms`). MSG91 / Gupshup join as new `match` arms. Platform SMS goes to +91 numbers only, with per-IP and global daily caps that alert the admins when hit.
- **Admin panel:** "Sign in with a one-time code" on the login page when `LOGIN.otp.admin` has a channel on → email + channel → 6-digit code page with resend countdown. Shares the per-email lockout with password login; audited (`otp_sent`, `login` method `otp_email` / `otp_sms`). Admin phone: `php artisan admin:create email name --phone=+91…`.
- **Apps (client / employee):** same handler with `TYPE_LOGIN` and a `User` once the API login module is built.

### 3.6 Cache (Redis) control
What the super admin sees and controls, built with the super-admin module (needs super-admin auth + the `php8.4-redis` extension first).

**Key rules that make control possible**
- Every app key is built with `redis_key(group, …)`; the **first segment is the group** (`systemConfig`, `plans`, `client`, `user`, `business`, `error-alert` …). The group list is the key registry in the `system-config-redis` skill.
- App cache keys live in the **`cache` Redis connection (DB 1)**, separate from locks and throttle keys (DB 0); queued jobs live in the database. "Clear cache" can then never drop a lock or a rate limit. (The helpers move to `Redis::connection('cache')` when this is built.)
- Never `FLUSHALL` / `FLUSHDB` from the app; deletes are by key or by group pattern with `SCAN` (`redis_forget_pattern`).

**Admin panel pages (`/admin/cache/*`)**
| Action | What it returns / does | Cost |
|---|---|---|
| Overview | total keys (`DBSIZE`), used memory, hit rate (`keyspace_hits/misses`), uptime, last group counts | O(1) — Redis `INFO` + cached counts |
| Group counts | keys per group | computed by a queued job (SCAN), cached 5 min; "Refresh" re-queues it — never a full scan inside a request (2 s rule) |
| List keys | keys of one group, optional search, cursor-paginated (SCAN `COUNT 100`) with TTL and size | bounded per page |
| View key | value preview (first 2 KB) + TTL | O(1) |
| Delete key | one key | O(1) |
| Clear group | all keys of a group, e.g. after a manual DB change | SCAN in a queued job for big groups |
| Clear all app cache | every group in the `cache` connection only | queued job |
Every delete / clear is written to `application_logs` (who, what, how many keys).

---

## 4. Notifications (Email, Push, WhatsApp, SMS)

### Flow
```
Event in a service (low stock, order confirmed, subscription expiring …)
  → $this->notificationHandler->notifyEmail / notifySms / notifyPush (NotificationHandler; event routing below is the planned extension)
      → resolve channels: event's default channels (NOTIFICATION_EVENTS config)
                          ∩ channels enabled platform-wide (NOTIFICATION_CHANNELS)
                          ∩ business / user preference
      → ONE bulk INSERT into notifications (status = queued), one row per recipient per channel
      → dispatch SendNotificationJob per row on the `notifications` queue (afterCommit)
Worker
  → channel driver (NotificationChannelContract::send(Notification $n))
      EmailChannel     → Laravel Mail (SMTP / SES)
      PushChannel      → FCM HTTP v1 (Android, iOS, Web) to the user's active device tokens
                         (token_uri fixed to https://oauth2.googleapis.com/token, access token cached per integration)
      WhatsAppChannel  → provider driver: Gupshup | Twilio | MSG91 (active + fallback chosen in config)
      SmsChannel       → provider driver: MSG91 | Twilio | Gupshup (active + fallback chosen in config)
  → update the row: status sent / failed, provider id, error, attempts, sent_at
```

- **Every fired notification is logged** in `notifications` — all four channels, success or failure.
- **Client panel shows only `channel = push`** for the logged-in user: list (cursor-paginated), unread count, mark read / mark all read. Unread count is kept in Redis `user:{id}:unread_push` (increment on send, reset on read) → the bell icon costs no DB query.
- Push to devices: one push row per **user**; the job fans out to every non-revoked `oauth_access_tokens.push_token` of that user and stores the per-device result in `meta`. Tokens FCM reports as invalid are cleared.
- New channel later (Telegram, in-app voice …) = one new class implementing `NotificationChannelContract` + a config entry.
- Every email / SMS / push text lives in the `templates` table, rendered by the placeholder-only renderer (`{{key}}` from a fixed list, `@if(key)`, `@items` — never Blade, never eval). System events (OTP, verify email, password reset) use platform templates only; clients cannot copy them.
- A client's own SMS / email / push credentials live in `client_integrations`, encrypted with the dedicated `INTEGRATIONS_KEY` encrypter (not `APP_KEY`), masked in responses, never logged. Calls to client hosts follow the outbound rules in §8.6.
- WhatsApp / SMS cost money → can be limited per plan (`plans` limits) and switched per business.

### Providers (decided)
| Channel | Providers | Notes |
|---|---|---|
| Push | **FCM** (HTTP v1) | Android, iOS and Web in one integration |
| SMS | **MSG91**, **Twilio**, **Gupshup** | MSG91 for India (DLT templates), Twilio for international |
| WhatsApp | **Gupshup**, **Twilio**, **MSG91** | approved WhatsApp templates per event |
| Email | SMTP / SES via Laravel Mail | |

Each provider is one driver class behind a per-channel contract (`SmsProviderContract`, `WhatsAppProviderContract`). The super admin picks the active provider and a fallback per channel in `NOTIFICATION_CHANNELS`, e.g.:
```json
{
  "email":    { "enabled": true, "provider": "smtp" },
  "push":     { "enabled": true, "provider": "fcm" },
  "sms":      { "enabled": true, "provider": "msg91",   "fallback": "twilio" },
  "whatsapp": { "enabled": true, "provider": "gupshup", "fallback": "twilio" }
}
```
If the active provider fails after its retries, the job retries once on the fallback; the row records which provider delivered it. Platform credentials stay in `.env` only.

### Retention
`app:housekeeping` deletes rows older than `APP_SETTINGS.retention.notifications_days` (180) in batches of 1000 (§3.5b). When volume grows, the table can be range-partitioned by month.

---

## 5. Built to last 20 years

| Principle | How it shows up |
|---|---|
| Versioned API | `/api/v1/...`; breaking changes only in `/v2`, both served side by side during migration |
| Standards over custom | OAuth2 (Passport), JSON, ISO-8601 dates, ISO currency codes, UTF-8mb4 |
| Contracts at every external edge | payment gateways, notification channels, file storage, PDF engine — swap a vendor by adding a class |
| Config in the DB, not in code | features, gateways, channels, templates, maintenance → changed without deploys |
| Thin framework coupling | business rules live in services; controllers/requests are thin adapters, so a framework upgrade touches little |
| Yearly upgrade rhythm | follow Laravel's yearly major; Rector + Pint + tests make upgrades mechanical |
| Data growth | indexes lead with `business_id`; ledgers append-only; summary tables for dashboards; retention + partitioning for logs/notifications; read replica ready |
| Observability | slow-request log, admin Queue jobs page, failed jobs, audit log |
| Tests | each module ships feature tests incl. tenant isolation; CI blocks merges on failure |

---

## 6. Additions to the build phases (see `01-Project-Plan.md` §5)
| Phase | Adds |
|---|---|
| 0. Foundation | Octane + FrankenPHP, Redis (cache/locks), database queue + Supervisor workers (§8), `optimize` on deploy, slow-request logging, MySQL statement timeout, `CheckMaintenance` |
| 1. Accounts | AppClient module, SystemConfig module, maintenance switch |
| 2+ | `notifications` table, NotificationHandler, Email + Push channels first; WhatsApp + SMS when providers are chosen |

## 7. Decisions (2026-12-02)
| # | Topic | Decision |
|---|---|---|
| 1 | App server | **Laravel Octane** (FrankenPHP server) |
| 2 | SMS / WhatsApp | **Twilio, MSG91, Gupshup** — all three as drivers, active + fallback per channel set by super admin |
| 3 | Push | **FCM** for Android, iOS, Web |
| 4 | Notification retention | `APP_SETTINGS.retention.notifications_days` (180) |

---

## 8. Hosting and cost (local, AWS, GCP) — 2026-12-07

**Rule: one code base, one `.env` switch per environment, nothing that needs a paid managed service to work.** Everything (web, MySQL / PostgreSQL, Redis, workers, scheduler) runs on **one Linux VM** until real traffic proves otherwise; then the same pieces move to more VMs. The app already avoids extras: queue = database, cron = panel + one crontab line, config = DB + Redis, push = FCM (free), mail = SES / any SMTP.

### 8.1 Where each piece runs
| Piece | Local | AWS (start) | GCP (start) | Paid service we do **not** buy at start |
|---|---|---|---|---|
| Server | your machine | **EC2 `t4g.small`** (2 vCPU ARM, 2 GB) → `t4g.medium` (4 GB); or **Lightsail 2 GB** (IPv4 + 3 TB transfer included) | **Compute Engine `e2-small`** → `e2-medium` | Elastic Beanstalk, ECS / Fargate, App Runner, Cloud Run |
| Web | `php artisan serve` | nginx (TLS with a free Cloudflare origin certificate, serves `public/build` directly) → Octane on `127.0.0.1:8000`; real IP from `CF-Connecting-IP` (`real_ip_header`), trusted proxies set in the app | same | ALB / Cloud Load Balancer, ACM, NAT Gateway |
| Database | MySQL / PostgreSQL | MySQL 8 on the VM (gp3 disk), bound to `127.0.0.1` | same (pd-balanced disk) | RDS / Aurora / Cloud SQL |
| Cache | `CACHE_STORE=database` (or local Redis) | Redis on the VM, `127.0.0.1` + `requirepass`, `maxmemory 128mb` | same | ElastiCache / Memorystore |
| Queue + workers | `php artisan queue:work` in a terminal | database queue + Supervisor (§8.3) | same | SQS, Pub/Sub, Horizon |
| Scheduler | `php artisan schedule:work` | one crontab line | same | EventBridge, Cloud Scheduler |
| Files | `storage/app` (private disk) | private S3 bucket, random file names; no `public/storage` symlink (§8.6) | private GCS bucket | EFS / Filestore |
| Email | `MAIL_MAILER=log` | SES (≈ $0.10 / 1000) | SES or any SMTP | — |
| Logs | `storage/logs` | `LOG_STACK=daily`, `LOG_DAILY_DAYS=14` on disk | same | CloudWatch Logs / Cloud Logging ingestion |
| CDN / DNS / DDoS | — | **Cloudflare free** in front (TLS, caching of static assets, cuts egress) | same | CloudFront, Cloud Armor |
| Backups | — | nightly `mysqldump` (server crontab) encrypted with an `age` public key (private key off the box) → private S3 bucket (Block Public Access, versioning + Object Lock, 30-day lifecycle; the VM role may only `PutObject`) + weekly EBS snapshot (Data Lifecycle Manager) | → GCS Nearline + snapshot schedule | AWS Backup / managed DB backups |
| Deploy | — | GitHub Actions (free minutes) builds the artefact → AWS SSM Run Command (GitHub OIDC role) runs the `deploy` script (§8.4); no open port 22 | same | CodePipeline / Cloud Build |

Rough monthly bill at start (list prices, check your region before buying): **AWS ≈ $15–20** (t4g.small ≈ $12 + 30 GB gp3 ≈ $2.4 + public IPv4 ≈ $3.6) or **Lightsail ≈ $12**; **GCP ≈ $15** (e2-small ≈ $12 + 30 GB disk ≈ $3). Next size up (4 GB) ≈ $25–30. A 1- or 3-year Savings Plan / committed use cuts the VM ≈ 30–40 %.

### 8.2 Bill traps (switch on a budget alert on day one — AWS Budgets / GCP Billing budget, free)
| Trap | Cost if left on | Avoid by |
|---|---|---|
| NAT Gateway (private subnet) | ≈ $32 / month + per GB | VM in a public subnet with a strict security group (80 / 443 from Cloudflare only, no port 22: shell and deploys via AWS SSM) |
| Load balancer | ≈ $16–20 / month each | none until there are 2 app servers |
| Managed DB / Redis | ≈ $12–60 / month each | on the VM until CPU or RAM is the limit |
| Public IPv4 addresses | ≈ $3.6 / month each (idle Elastic IPs too) | one IP, release unused ones |
| CloudWatch / Cloud Logging ingestion, detailed monitoring | per GB / per metric | logs on disk with rotation; basic monitoring |
| Data transfer out | per GB | Cloudflare caching, gzip / brotli, paginated APIs |
| Old snapshots, unattached disks | per GB-month | lifecycle rules (keep 4 weekly) |

### 8.3 Workers — configured on the server, not in code
Supervisor (free, from the OS package manager) runs the long-lived processes. Change `numprocs` / `--queue` and run `supervisorctl update`; no code change, no extra service.
```ini
; /etc/supervisor/conf.d/apibackend.conf  (paths: /var/www/apibackend, user www-data)
[program:web]
; behind nginx (proxy_pass http://127.0.0.1:8000); --workers=2 on a 2 GB VM
command=php /var/www/apibackend/artisan octane:start --server=frankenphp --host=127.0.0.1 --port=8000 --workers=auto --max-requests=1000
user=www-data
autostart=true
autorestart=true

[program:worker]
; fast queues — numprocs: 1 on 2 GB, 2–4 on 4 GB+
command=php /var/www/apibackend/artisan queue:work database --queue=critical,notifications,default,reports --sleep=3 --tries=3 --timeout=120 --max-time=3600 --memory=128
process_name=%(program_name)s_%(process_num)02d
numprocs=1
user=www-data
autostart=true
autorestart=true
stopwaitsecs=130

[program:worker-long]
; panel "Run now" / commands — always 1
command=php /var/www/apibackend/artisan queue:work database --queue=long --sleep=5 --tries=1 --timeout=3600 --max-time=3600 --memory=256
user=www-data
autostart=true
autorestart=true
stopwaitsecs=3610
```
Crontab (`crontab -u www-data -e`): `* * * * * cd /var/www/apibackend && php artisan schedule:run >> /dev/null 2>&1` — every cron itself is managed in the admin panel.
- Workers exit after `--max-time` / `--memory` and Supervisor restarts them: memory never creeps, a deploy is picked up within the hour (the deploy script restarts them at once).
- The `long` queue is re-offered after `DB_QUEUE_RETRY_AFTER` (90 s), but a run is claimed atomically (`queued → running`), so a second delivery does nothing.
- Memory on a 2 GB VM: MySQL `innodb_buffer_pool_size=512M`, Redis `maxmemory 128mb` + `allkeys-lru` (the queue is in the DB; alert on `evicted_keys` > 0, because eviction also drops throttle keys), Octane `--workers=2`, 1 + 1 queue workers, 1 GB swap file as a safety net.

### 8.4 Deploy (same on AWS, GCP, any VM)
CI (GitHub Actions) runs the tests, `composer audit` and `npm audit` (must report 0), builds the admin assets and the Vue app, and ships one built artefact; the server never runs `npm` or package install scripts. On the VM (via SSM, or a self-hosted runner that pulls):
```sh
tar -xzf release.tgz -C /var/www/apibackend   # code owned by the deploy user; www-data writes only storage/ and bootstrap/cache
composer install --no-dev --classmap-authoritative --no-interaction --no-scripts
php artisan migrate --force
php artisan optimize             # config, routes, events, views cached
php artisan queue:restart        # workers finish their current job, then reload
php artisan octane:reload
```
`.env` per server: `APP_ENV=production`, `APP_DEBUG=false`, `LOG_LEVEL=warning`, `SESSION_SECURE_COOKIE=true`, `CACHE_STORE=redis`, `REDIS_PASSWORD`, `QUEUE_CONNECTION=database`, `SESSION_DRIVER=database`, `LOG_STACK=daily`, `MAIL_MAILER=ses` (or `smtp`), `INTEGRATIONS_KEY`, secrets as listed in `.env.example`. `php.ini`: `zend.exception_ignore_args=On`. Local keeps `CACHE_STORE=database`, `MAIL_MAILER=log`.

### 8.5 When to grow (only when a metric says so)
| Signal | Step | Extra cost |
|---|---|---|
| CPU > 70 % or RAM full for days | resize the VM (t4g.medium / e2-medium, then large) | ≈ +$12–25 |
| DB fights the web for RAM | move MySQL to its own VM (or RDS / Cloud SQL if the budget allows) | ≈ +$12–25 |
| Queue backlog in the panel | raise `numprocs`, or a 2nd VM running only workers (same code, no web) | ≈ +$12 |
| One server is not enough / must survive a server loss | 2+ app VMs + load balancer, files on S3 / GCS, Redis on its own VM | LB ≈ +$18 |
Nothing in the code changes at any step: only `.env` (DB host, Redis host, filesystem disk) and Supervisor counts.

### 8.6 Security baseline
- **Headers** (one middleware): CSP (nonce on the admin panel), `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, `Referrer-Policy`, HSTS. CORS allows only the Vue app origin(s).
- **EC2:** IMDSv2 required, hop limit 1.
- **Outbound calls to client hosts** (SMTP, SMS, webhooks): resolve once, refuse private / loopback / link-local / `169.254.169.254`, connect to that pinned IP; SMTP ports 25 / 465 / 587 / 2525 only; otherwise HTTPS only, `withoutRedirecting()`, short timeouts; a failed test answers a generic error code, never the remote reply.
- **Files:** logos and uploads on private storage (S3 in AWS, local disk locally) with random names. Logos are small and served through the app's own URL with a long cache (or a data URI in emails / PDFs); private documents through short-lived signed URLs; invoice links in SMS use a random 32-character token route with a rate limit.
