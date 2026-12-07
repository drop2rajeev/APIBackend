---
name: system-config-redis
description: Use when reading or writing application settings (system_configs), adding a Redis cache key, or reducing DB calls in APIBackend. Covers the DB-level config concept from V3Backend, the Redis key registry and invalidation rules, and where credentials may live.
---

# DB-level config + Redis caching

## Application config lives in the DB (built — see Document/03 §3.3)
- Model `App\Models\SystemConfig`: `setting('KEY', 'dot.path', $default)`, `getValue('KEY', fresh: false)`, `setValue(...)`, `refreshConfig('KEY')`; served by the `CachedModel` trait (all rows under `model:system_configs:all`, 24 h, dropped on save).
- `App\Traits\CachedModel` — reuse for every small, rarely changed table: `use CachedModel;` then `Model::cached()->where(...)/firstWhere(...)/find(...)` (an Eloquent Collection of real models, casts work). Rows are cached as plain arrays (`cache.serializable_classes = false`) and hydrated once per request (scoped binding, Octane-safe). Optional overrides: `cacheTtl()`, `cacheStore()`, `cachedQuery()`. A query-builder `update()` / `delete()` fires no event → call `Model::flushCache()`. Not for large or often-written tables.
- Two rows only: `APP_SETTINGS` (maintenance, error_alert, retention, fcm, sms) and `LOGIN` (google, github, otp). A new setting is a new **section** in one of them (defaults in `SystemConfigSeeder::run()`; stored values win on re-seed), read with a dot path `SystemConfig::setting('APP_SETTINGS', 'section.field')`; a new key only for a genuinely separate area (e.g. PAYMENT_GATEWAYS). Its secrets go in `config/services.php` (env) and in `SystemConfigController::SECRETS`, never in the row.
- Edited by super admins at Admin → System Config.

## Original notes
- Table `system_configs` (`config_key` UNIQUE, `config_value` JSON). Model `App\Models\SystemConfig`, ported from V3Backend (`CPBackend/V3Backend/application/app/Models/Global/SystemConfig.php`).
- Read: `SystemConfig::getValue('KEY')` (Redis, 24h). Pass `fresh: true` only for routing data where a stale copy is dangerous.
- Write: `SystemConfig::setValue('KEY', [...])` — writes the row and refreshes Redis. After a manual SQL change: `SystemConfig::refreshConfig('KEY')`.
- Super admin edits configs through the SystemConfig module; new keys get a seeder default.
- Known keys: `APP_SETTINGS`, `PAYMENT_GATEWAYS`, `SUBSCRIPTION`, `INVOICE_DEFAULTS`, `BUSINESS_TYPES`, `UNITS`.

## Secrets never in the DB
Keys, secrets, passwords, tokens, webhook secrets → `.env` → `config/services.php` (`env()` with **no default**; never call `env()` outside config files). The DB row holds only non-secret values (enabled, mode, limits). Missing env → fail closed with 422 "not configured". Exception: a client's own SMS / email / push / gateway credentials live in `client_integrations`, encrypted with the dedicated `INTEGRATIONS_KEY` encrypter (not `APP_KEY`), masked in responses, never logged. All message / invoice texts live in the `templates` table, not in config.

## Redis helpers (`app/Helpers/AppHelpers.php`)
`redis_key(group, ...parts)`, `redis_remember($key, $ttl, fn () => ...)`, `redis_get($key)`, `redis_forget(...$keys)`, `redis_forget_pattern($glob)` (SCAN, never KEYS).
- Always build keys with `redis_key()`; the **first segment is the group** from the registry below — the super admin cache screen counts and clears by group (`Document/03-Platform-Architecture.md` §3.6).
- App cache uses the `cache` Redis connection (DB 1), apart from locks / throttle keys (the queue is in the database). Never `FLUSHALL`/`FLUSHDB`.

## Key registry — add new keys here and in `Document/01-Project-Plan.md`
| Key | Holds | Invalidate when |
|---|---|---|
| `systemConfig:{KEY}` | config row | `setValue()` |
| `plans:active` | active plans | plan saved |
| `business:{id}:subscription` | ends_at, status, plan limits | payment / renewal / expiry job / suspend |
| `user:{id}:client:{client_id}:access` | access map: businesses, role, areas × level, money | any departments / business_users / business change (bump the client's version key) |
| `business:{id}:settings` | business row + settings | business saved |
| `business:{id}:categories` | product category dropdown | category saved |
| `business:{id}:low_stock_count` | badge count | any stock movement |

## Rules
- Cache small, frequently read, rarely written data. Never cache transactional lists (orders, ledgers).
- The service that writes the data forgets the key, after the DB transaction commits (`DB::afterCommit`).
- TTL ≤ 24h; subscription TTL ≤ seconds until `ends_at`.
- A normal business request should cost 1–2 queries: auth, tenant, subscription and config come from Redis.
