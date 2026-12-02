---
name: system-config-redis
description: Use when reading or writing application settings (system_configs), adding a Redis cache key, or reducing DB calls in APIBackend. Covers the DB-level config concept from V3Backend, the Redis key registry and invalidation rules, and where credentials may live.
---

# DB-level config + Redis caching

## Application config lives in the DB
- Table `system_configs` (`config_key` UNIQUE, `config_value` JSON). Model `App\Models\Global\SystemConfig`, ported from V3Backend (`CPBackend/V3Backend/application/app/Models/Global/SystemConfig.php`).
- Read: `SystemConfig::getValue('KEY')` (Redis, 24h). Pass `fresh: true` only for routing data where a stale copy is dangerous.
- Write: `SystemConfig::setValue('KEY', [...])` — writes the row and refreshes Redis. After a manual SQL change: `SystemConfig::refreshConfig('KEY')`.
- Super admin edits configs through the SystemConfig module; new keys get a seeder default.
- Known keys: `APP_SETTINGS`, `PAYMENT_GATEWAYS`, `SUBSCRIPTION`, `INVOICE_DEFAULTS`, `MAIL_TEMPLATES`, `BUSINESS_TYPES`, `UNITS`.

## Secrets never in the DB
Keys, secrets, passwords, tokens, webhook secrets → `.env` → `config/system_config.php` (`env()` with **no default**). The DB row holds only non-secret values (enabled, mode, limits). Missing env → fail closed with 422 "not configured".

## Redis helpers (`app/Helpers/AppHelpers.php`)
`redis_key(group, ...parts)`, `redis_remember($key, $ttl, fn () => ...)`, `redis_get($key)`, `redis_forget(...$keys)`, `redis_forget_pattern($glob)` (SCAN, never KEYS).
- Always build keys with `redis_key()`; the **first segment is the group** from the registry below — the super admin cache screen counts and clears by group (`Document/03-Platform-Architecture.md` §3.4).
- App cache uses the `cache` Redis connection (DB 1), never the queue DB. Never `FLUSHALL`/`FLUSHDB`.

## Key registry — add new keys here and in `Document/01-Project-Plan.md`
| Key | Holds | Invalidate when |
|---|---|---|
| `systemConfig:{KEY}` | config row | `setValue()` |
| `plans:active` | active plans | plan saved |
| `business:{id}:subscription` | ends_at, status, plan limits | payment / renewal / expiry job / suspend |
| `user:{id}:businesses` | `{business_id: role}` | employee or business changed |
| `business:{id}:settings` | business row + settings | business saved |
| `business:{id}:categories` | product category dropdown | category saved |
| `business:{id}:low_stock_count` | badge count | any stock movement |

## Rules
- Cache small, frequently read, rarely written data. Never cache transactional lists (orders, ledgers).
- The service that writes the data forgets the key, after the DB transaction commits (`DB::afterCommit`).
- TTL ≤ 24h; subscription TTL ≤ seconds until `ends_at`.
- A normal business request should cost 1–2 queries: auth, tenant, subscription and config come from Redis.
