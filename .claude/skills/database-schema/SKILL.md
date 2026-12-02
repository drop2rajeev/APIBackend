---
name: database-schema
description: Use when adding or changing a MySQL table, column, index or migration in APIBackend. Holds the column conventions (prefixed ids, tenant columns, money/qty types, enums, JSON for optional data) and the "keep parameters minimal" rule.
---

# Database schema rules (MySQL 8 and PostgreSQL)

## Structure
- **One migration file** for the whole application: `database/migrations/2026_12_02_100000_create_application_tables.php`, tables top-down by hierarchy (LEVEL 0 admin → 5 logs). A new table goes in the right level, after the tables it points to — until the schema is live; after that, changes go in a new migration.
- Every application table has `created_at`, `updated_at`, `created_by`, `updated_by` (use the file's `$adminAudit` / `$userAudit` closures) and **every column and table has a `->comment()`**.
- Foreign key columns end with the key they point to (`owner_user_id`, `customer_party_id` …); only `created_by` / `updated_by` are exempt.
- Clear column names (`quantity`, `date_of_birth`, `reference_id`, `order_type`), never bare `qty`, `type`, `ref_id`.
- After a schema change, regenerate section 4 of `Document/02-Database-Architecture.md` from the live schema.

## Must run on both MySQL and PostgreSQL
- Only portable Blueprint types: no `set()`, no MySQL-only column options, no raw MySQL SQL in migrations. Multi-role flags = booleans.
- JSON columns: `jsonb()` (JSONB on pgsql, JSON on MySQL).
- Queries: no `FIND_IN_SET`, `GROUP_CONCAT`, `IFNULL`, backtick-quoted raw SQL or other MySQL-only functions; prefer Eloquent / builder methods. Raw SQL must be valid on both.
- Case: `App\Database\CaseInsensitiveQueryBuilder` (installed in `AppServiceProvider::register()`) makes text `=`, `!=`, `IN`, `LIKE` case-insensitive on pgsql; folded columns cannot use a plain index there, so a hot lookup column gets an expression index `lower(col)` on pgsql or goes in the builder's `EXCEPT` list with values normalised on write (as emails are, stored lowercase).
- DB errors: payload errors map to 4xx in `ExceptionHandler` via `MYSQL_CLIENT_ERRORS` (driver code) and `PGSQL_CLIENT_ERRORS` (SQLSTATE) — add both when adding one.

Source of truth: `Document/02-Database-Architecture.md`. Update that document in the same change as any migration.

## Keep it lean
- Add a column only when a current feature reads it. Optional / rarely used data → the table's JSON column (`settings`, `export_details`, `snapshot`).
- Add a table only when a module needs it; check section 12 ("Later") of the doc first.

## Column conventions
| Thing | Rule |
|---|---|
| PK | `{singular}_id` BIGINT UNSIGNED AUTO_INCREMENT (`$table->id('product_id')`) |
| Tenant | `client_id` + `business_id` FKs on every business-level table |
| Audit | `created_by` FK users, NOT NULL, on user-created rows |
| Dates | `datetimes()` / `softDeletesDatetime()` / `dateTime()` — **never** `timestamps()` / `timestamp()` (TIMESTAMP ends 2038-01-19) |
| Money | `decimal(12,2)`; rates `decimal(5,2)`; FX `decimal(12,6)` |
| Quantity | `decimal(12,3)` |
| Fixed lists | `enum(...)` + matching PHP backed enum in `app/Enums` |
| Soft delete | only master data (users, clients, businesses, products, parties) |
| Transactions | never deleted — `status = cancelled` |
| FKs | declared, `restrictOnDelete()` |
| Indexes | lead with `business_id`; unique document numbers per `business_id` |
| Snapshots | orders/purchases freeze party + own-business details (incl. addresses) in `party_info` / `business_info` JSON at confirm (V3 `client_info`); documents print from them, never live rows |
| Emails | never stored with a capital letter. Two layers: (1) **model level** — every model with an `email` (or `recipient`) column has the `Attribute::set` mutator lowercasing + trimming it (see `User`, `Admin`); (2) **DB level** — `DB::statement("ALTER TABLE {t} ADD CONSTRAINT {t}_email_lowercase CHECK (MD5(email) = MD5(LOWER(email)))")` right after the `Schema::create` — MD5 compares bytes, so it works on MySQL's case-insensitive collation and on pgsql that blocks raw SQL / `DB::table()` too. Do not put this in `AppServiceProvider`. Lookups lowercase the input. |
| Addresses | client, warehouse and party: address columns in their own table; business: `business_addresses` (billing / delivery, each with contact email + phone) |
| Ledgers | `stock_movements`, `z_application_log` are append-only (rows never edited) |

## Denormalised fields — always updated in the same `DB::transaction`
- `stocks.quantity` (per warehouse) ← `stock_movements`; `products.total_stock_quantity` = sum of its `stocks.quantity`; `product_batches.qty` per warehouse
- `products.cost_price` ← weighted average of `purchase_items.landed_cost` on receive
- `orders.cost_total` ← Σ `order_items.unit_cost` × qty (snapshot at confirm, never recalculated)
- `orders.commission_total` ← active `commissions` of the order
- `orders/purchases.paid_amount`, `payment_status` ← `payments` (any number of part payments)
- `parties.balance_amount` ← orders, purchases, payments, payable commissions
- `businesses.subscription_ends_at` ← `subscriptions`

## Document numbers
No sequences table. `purchase_no` / `order_no` / `invoice_no` = per business per Indian financial year: lock, take the highest number of that business in the current FY, + 1 (e.g. `INV/2026-27/0001`); the unique key per business catches any race.

## Migrations
- One migration per module change; all tables of one change in one file.
- Never edit a migration that has run — add a new one.
- Seeders: plans, super admin, `system_configs` defaults (no secrets).
