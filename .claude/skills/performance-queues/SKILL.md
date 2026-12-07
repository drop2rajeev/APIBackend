---
name: performance-queues
description: Use when writing any endpoint, job, scheduled task or external call in APIBackend. Enforces the 2-second worst-case response budget, Octane-safe code, database-queue worker rules, and super-admin runtime controls (maintenance, app clients, system config).
---

# Performance, workers & runtime control

Source: `Document/03-Platform-Architecture.md`.

## 2-second budget — in the request only DB + Redis
- Never call email/SMS/WhatsApp/push/PDF/export/gateway APIs inside a request → dispatch a job.
- Webhooks: verify signature, enqueue on `critical`, return 200.
- Lists paginate (`per_page ≤ 100`); ledgers use cursor pagination. Dashboards read summary rows, not full aggregations.
- Unavoidable outbound HTTP in a request: `Http::timeout(1)->connectTimeout(0.5)`, no retry.
- Calls to a client's own host (SMTP / SMS / webhook): pinned resolved IP, private / loopback / link-local / 169.254.169.254 refused, HTTPS only, `withoutRedirecting()` (`Document/03` §8.6).
- Target 1–3 queries per request; auth, tenant, subscription, config, maintenance come from Redis.

## Smart DB calls (checklist for every query)
1. **Needed at all?** Is the value already loaded, in Redis, or implied by the data's own rules (e.g. a row older than the retention is always expired — no `expires_at` check)?
2. **One read.** Fetch the small set once on an index (`recipient, type, expires_at`), then work in memory: sums, matches (`hash_equals` for secrets), choosing the newest. Never query the same rows twice in one call.
3. **One atomic write.** `UPDATE … WHERE <condition>` and read the affected-row count — that is both the check and the lock (two simultaneous submits: one wins). Don't select-then-update; don't write when there is nothing to change (e.g. void other codes only if any exist).
4. **Redis for hot, small, short-lived state:** counters, cooldowns (store the end time as the value), rate limits, config, access maps, `CachedModel` tables.
5. **No loops of queries / N+1:** eager-load, `whereIn`, `upsert`, keyed arrays; `select` only the columns used.
6. **Bulk = batches of one statement:** `DeletesInBatches` (`DELETE … ORDER BY key LIMIT 1000`; pgsql via ctid) — never `pluck` ids then delete.
7. **Every hot-path `WHERE` / `ORDER BY` uses an index**; a new hot query adds its index in the migration.
8. **Prove it:** a query-count test (`DB::enableQueryLog()`, `assertSame(n, count(DB::getQueryLog()))`) for every hot path, like `OtpHandlerTest::test_db_queries_stay_minimal`.

## Octane-safe code
- No request data in static properties or singletons; per-request objects (tenant context) are bound with `scoped()`.
- No growing in-memory arrays across requests.

## Jobs (database queue + Supervisor workers, no Horizon)
| Queue | Use |
|---|---|
| `critical` | payments, webhooks, subscription activation |
| `notifications` | email, push, WhatsApp, SMS |
| `default` | PDFs, recalculations, audit diffs |
| `reports` | exports, heavy reports |
- Jobs that touch tenant data carry `client_id`, business ids and `canSeeMoney` and restore the tenant context.
- Every job sets `$tries`, `backoff()`, `$timeout`, is idempotent, and is dispatched `afterCommit()` when inside a transaction. Use `ShouldBeUnique` where duplicates hurt.

## Super admin runtime controls
- Maintenance = `APP_SETTINGS.maintenance` read by `CheckMaintenance` (first middleware); super admin and allowed apps bypass. Never rely on `php artisan down` (needs shell, blocks the admin too).
- Apps = Passport OAuth clients managed by the AppClient module; secret shown once, rotate/revoke via API.
- Config = SystemConfig module; every change audited in `application_logs`; no secrets in the DB.
- Queue jobs = Admin → Queue jobs (`JobMonitorService`): live counts, delete waiting, failed retry / edited retry (class-locked) / delete / retry all / flush. Never weaken the edited-payload class check.
- Crons = `cron_masters` / `cron_logs` + `CronService` (admin panel → Cron jobs). A new scheduled task is registered there, not hard-coded in `routes/console.php`. Commands run via Artisan only, never a shell: keep the character allowlist, the per-word `escapeshellarg` and the blocked list in `CronService` when changing it.
