# APIBackend — Platform Architecture (runtime, performance, control, notifications)

> Created: 2026-12-02 · Companion to `01-Project-Plan.md` and `02-Database-Architecture.md`
> Goals: lightweight, fast boot, every response ≤ **2 s in the worst case**, maintainable for **20 years**, fully controllable by the super admin.

---

## 1. Runtime: boot once, serve many

| Layer | Choice | Why |
|---|---|---|
| App server | **Laravel Octane + FrankenPHP** (`octane:start --workers=auto --max-requests=1000`) | Framework boots once per worker, not per request → ~5–15 ms framework overhead instead of ~40–80 ms. Single binary, HTTP/2 + HTTP/3. Same approach as V3Backend (Octane). |
| PHP | 8.4, OPcache on, `opcache.validate_timestamps=0` in production, preload | No file stat / recompile per request. |
| Autoload | `composer install --no-dev --classmap-authoritative` | No filesystem lookups for classes. |
| Caches | `php artisan optimize` (config, routes, events) on every deploy | Config and routes loaded from one cached file. |
| Stateless API | No sessions or cookies for API routes; Bearer tokens only | Nothing to read/write per request; scales horizontally. |
| Cache / queue / locks | **Redis** for cache, queues, rate limits, maintenance flag | One in-memory hop instead of DB. Needs the `php8.4-redis` extension (not installed yet). |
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
| Invoice / commercial invoice PDF | `default` queue → file path saved → push notification "Invoice ready" (or generated on first download if < 1 s) |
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

### Workers (Laravel Horizon on Redis)
| Queue | Priority | Examples | Workers (start) |
|---|---|---|---|
| `critical` | 1 | payment webhooks, subscription activation | 2 |
| `notifications` | 2 | email, push, WhatsApp, SMS | 3 (auto-scale) |
| `default` | 3 | PDFs, stock recalculation, audit diff | 2 |
| `reports` | 4 | exports, large reports | 1 |

- Horizon gives the dashboard, auto-balancing, retries, failed-job list; runs under **Supervisor/systemd** (`php artisan horizon`) plus the scheduler (`php artisan schedule:work` or cron).
- Every job: `$tries`, `backoff()` (e.g. 10 s, 60 s, 300 s), `$timeout`, idempotent (safe to run twice), `ShouldBeUnique` where duplicates hurt (payments).
- Jobs dispatched inside a DB transaction use `->afterCommit()`.

---

## 3. Super admin control panel

All from the API (no server shell needed), all audited in `z_application_log`.

### 3.1 Application down / up (maintenance)
- `system_configs` key **`MAINTENANCE`**: `{ enabled, message, retry_after, ends_at, allow_app_ids: [] }`.
- `CheckMaintenance` middleware (first in the API stack) reads it from Redis (one GET). When enabled → **503** `{ message, data: { retry_after, ends_at } }` for every API request except allowed OAuth apps. The super admin web panel (`/admin`, session guard `admin`) is never blocked, so it can always switch maintenance off.
- Optional `ends_at` → scheduler switches maintenance off automatically.
- Finer switches without full downtime:
  | Scope | How |
  |---|---|
  | One client | `clients.status = suspended` (402/403 on their requests) |
  | One application | revoke its OAuth client (all its tokens stop working) |
  | One feature / module | `FEATURE_FLAGS` config key, checked by a `feature:{name}` middleware |

### 3.2 Register / manage applications (OAuth clients)
Module **AppClient** (tables: Passport `oauth_clients`):
| Action | Notes |
|---|---|
| Register app | name, grant type (`password` for apps where users log in, `client_credentials` for server-to-server), confidential yes/no, optional owner client (a client's own custom software) |
| Show credentials | `client_id` always; `client_secret` **only once** at create / rotate (stored hashed) |
| Rotate secret | new secret, old one stops working |
| Revoke / restore | revoke also revokes its tokens |
| List & usage | active tokens / devices per app |
No app can call the API without a client the super admin created → "no app without our permission".

### 3.3 System config
Module **SystemConfig** (table `system_configs`, Redis-cached):
| Action | Notes |
|---|---|
| List / view keys | |
| Add key | key name `UPPER_SNAKE`, JSON value, description |
| Update value | validated against the key's expected shape; Redis refreshed on save |
| Refresh cache | for manual DB changes |
| Delete key | only keys not marked `is_system` |
Secrets are never stored here (env only). Every change → `z_application_log` with the diff.

### 3.4 Cron jobs and commands (built 2026-12-02, modelled on V3Backend's CronMaster)
Admin panel → **Cron jobs** (`/admin/crons`), tables `crons` + `cron_logs`, one `CronService`.
- **Register a cron:** name, Artisan command, frequency (daily / weekly / monthly at a time, or a custom 5-field expression), skip-overlap, run in background, one-time. Pause / resume / edit / delete; run totals and average duration per cron.
- **Scheduler:** `routes/console.php` registers every active row with Laravel's scheduler (list cached 24h, dropped on any change), so a new cron needs no deploy. Overlap lock = 2× the cron's own interval (a crashed run cannot block an every-5-minutes cron for a day). Output is stored per run.
- **Run now / run any command:** queued, executed on a worker with `Artisan::call` (never in the request); the run page shows output, duration and peak memory and refreshes until done.
- **Safety:** only registered Artisan commands; characters limited to letters, digits, spaces and `: _ - . = , / @ % +` (no shell chaining); each word is shell-quoted when the scheduler builds the command line; destructive / never-ending commands are blocked (`migrate:fresh`, `db:wipe`, `key:generate`, `down`, `tinker`, `queue:work` …).
- **Server:** one cron entry `* * * * * cd <app> && php artisan schedule:run` + a queue worker.

### 3.5 Cache (Redis) control
What the super admin sees and controls, built with the super-admin module (needs super-admin auth + the `php8.4-redis` extension first).

**Key rules that make control possible**
- Every app key is built with `redis_key(group, …)`; the **first segment is the group** (`systemConfig`, `plans`, `client`, `user`, `business`, `error-alert` …). The group list is the key registry in the `system-config-redis` skill.
- App cache keys live in the **`cache` Redis connection (DB 1)**, separate from queues / Horizon / locks (DB 0). "Clear cache" can then never delete a queued job. (The helpers move to `Redis::connection('cache')` when this is built.)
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
Every delete / clear is written to `z_application_log` (who, what, how many keys).

---

## 4. Notifications (Email, Push, WhatsApp, SMS)

### Flow
```
Event in a service (low stock, order confirmed, subscription expiring …)
  → NotificationService::send(event, recipients, data)
      → resolve channels: event's default channels (NOTIFICATION_EVENTS config)
                          ∩ channels enabled platform-wide (NOTIFICATION_CHANNELS)
                          ∩ business / user preference
      → ONE bulk INSERT into notifications (status = queued), one row per recipient per channel
      → dispatch SendNotificationJob per row on the `notifications` queue (afterCommit)
Worker
  → channel driver (NotificationChannelContract::send(Notification $n))
      EmailChannel     → Laravel Mail (SMTP / SES)
      PushChannel      → FCM HTTP v1 (Android, iOS, Web) to the user's active device tokens
      WhatsAppChannel  → provider driver: Gupshup | Twilio | MSG91 (active + fallback chosen in config)
      SmsChannel       → provider driver: MSG91 | Twilio | Gupshup (active + fallback chosen in config)
  → update the row: status sent / failed, provider id, error, attempts, sent_at
```

- **Every fired notification is logged** in `notifications` — all four channels, success or failure.
- **Client panel shows only `channel = push`** for the logged-in user: list (cursor-paginated), unread count, mark read / mark all read. Unread count is kept in Redis `user:{id}:unread_push` (increment on send, reset on read) → the bell icon costs no DB query.
- Push to devices: one push row per **user**; the job fans out to every non-revoked `oauth_access_tokens.push_token` of that user and stores the per-device result in `meta`. Tokens FCM reports as invalid are cleared.
- New channel later (Telegram, in-app voice …) = one new class implementing `NotificationChannelContract` + a config entry.
- Templates per event + channel in `NOTIFICATION_TEMPLATES` config (title/body with `{placeholders}`).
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
If the active provider fails after its retries, the job retries once on the fallback; the row records which provider delivered it. Credentials stay in `.env` only.

### Retention (decided: 6 months or 500 per user)
`NOTIFICATION_RETENTION` config: `{ "months": 6, "max_per_user": 500 }`. A daily job, in small batches:
1. deletes rows older than 6 months;
2. per user, keeps only the newest 500 rows (older ones deleted even if under 6 months).
Rows without a user (e.g. SMS to a walk-in customer) follow the 6-month rule only. When volume grows, the table can be range-partitioned by month.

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
| Observability | slow-request log, Horizon dashboard, failed jobs, activity log |
| Tests | each module ships feature tests incl. tenant isolation; CI blocks merges on failure |

---

## 6. Additions to the build phases (see `01-Project-Plan.md` §5)
| Phase | Adds |
|---|---|
| 0. Foundation | Octane + FrankenPHP, Redis (cache/queue/locks), Horizon + Supervisor, `optimize` on deploy, slow-request logging, MySQL statement timeout, `CheckMaintenance` |
| 1. Accounts | AppClient module, SystemConfig module, maintenance switch |
| 2+ | `notifications` table, NotificationService, Email + Push channels first; WhatsApp + SMS when providers are chosen |

## 7. Decisions (2026-12-02)
| # | Topic | Decision |
|---|---|---|
| 1 | App server | **Laravel Octane** (FrankenPHP server) |
| 2 | SMS / WhatsApp | **Twilio, MSG91, Gupshup** — all three as drivers, active + fallback per channel set by super admin |
| 3 | Push | **FCM** for Android, iOS, Web |
| 4 | Notification retention | **6 months or 500 rows per user**, whichever comes first |
