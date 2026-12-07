---
name: performance-queues
description: Use when writing any endpoint, job, scheduled task or external call in APIBackend. Enforces the 2-second worst-case response budget, Octane-safe code, Redis queues/Horizon worker rules, and super-admin runtime controls (maintenance, app clients, system config).
---

# Performance, workers & runtime control

Source: `Document/03-Platform-Architecture.md`.

## 2-second budget — in the request only DB + Redis
- Never call email/SMS/WhatsApp/push/PDF/export/gateway APIs inside a request → dispatch a job.
- Webhooks: verify signature, enqueue on `critical`, return 200.
- Lists paginate (`per_page ≤ 100`); ledgers use cursor pagination. Dashboards read summary rows, not full aggregations.
- Unavoidable outbound HTTP in a request: `Http::timeout(1)->connectTimeout(0.5)`, no retry.
- Target 1–3 queries per request; auth, tenant, subscription, config, maintenance come from Redis.

## Octane-safe code
- No request data in static properties or singletons; per-request objects (tenant context) are bound with `scoped()`.
- No growing in-memory arrays across requests.

## Jobs (Redis + Horizon)
| Queue | Use |
|---|---|
| `critical` | payments, webhooks, subscription activation |
| `notifications` | email, push, WhatsApp, SMS |
| `default` | PDFs, recalculations, audit diffs |
| `reports` | exports, heavy reports |
- Every job sets `$tries`, `backoff()`, `$timeout`, is idempotent, and is dispatched `afterCommit()` when inside a transaction. Use `ShouldBeUnique` where duplicates hurt.

## Super admin runtime controls
- Maintenance = `APP_SETTINGS.maintenance` read by `CheckMaintenance` (first middleware); super admin and allowed apps bypass. Never rely on `php artisan down` (needs shell, blocks the admin too).
- Apps = Passport OAuth clients managed by the AppClient module; secret shown once, rotate/revoke via API.
- Config = SystemConfig module; every change audited in `z_application_log`; no secrets in the DB.
- Queue jobs = Admin → Queue jobs (`JobMonitorService`): live counts, delete waiting, failed retry / edited retry (class-locked) / delete / retry all / flush. Never weaken the edited-payload class check.
- Crons = `crons` / `cron_logs` + `CronService` (admin panel → Cron jobs). A new scheduled task is registered there, not hard-coded in `routes/console.php`. Commands run via Artisan only, never a shell: keep the character allowlist, the per-word `escapeshellarg` and the blocked list in `CronService` when changing it.
