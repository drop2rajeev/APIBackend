# APIBackend — Database Architecture (MySQL 8 or PostgreSQL)

> Updated: 2026-12-07 (one migration for the whole database; admin devices on API sign-ins; resets by code; clients account-only; clearer names) · One migration file: `database/migrations/0001_01_01_000000_create_database.php` — framework, then LEVEL 0 → 5, read top to bottom.
> Section 4 is **generated from the live schema** (every column has a DB comment) — regenerate it after any schema change.

---

## 1. Rules

| Rule | Detail |
|---|---|
| One file, hierarchy order | The **whole database** (Laravel framework tables, Passport, application) is one migration, read top to bottom: Base · Framework, then LEVEL 0 → 5; a table always comes after the tables it points to. 45 tables. |
| Not created | `password_reset_tokens` / admin reset tokens (every reset is a code via `OtpHandler`), `admin_devices` (a device = an API sign-in row in `oauth_access_tokens`), `oauth_auth_codes` / `oauth_device_codes` (only `/oauth/token` is served), `job_batches` (no batches). |
| API only | Every portal — admin, client, employee, later customer — talks to the API; frontends (React admin; Vue.js client + employee, in this repo; the Blade admin is being deleted) hold no data of their own. `sessions` serves only the temporary Blade admin panel. |
| Owner of each fact | Person facts (name, email, username, phone, birthday) only in `users` / `admins`; shop facts (name, logo, GSTIN, addresses, code) only in `businesses` and `business_addresses`; `clients` keeps account settings only (owner, currency, FY start, status, trial). |
| Names | Every table, column, variable and method name says what it holds or does, without a comment: `code_hash` (not `code`), `product_batch_id`, `system_config_id`, `application_logs`, `cron_masters` + `cron_logs`. No prefixes like `z_` and no abbreviations (`quantity`, never `qty`) except well-known ones: `id`, `gstin`, `hsn_code`, `mrp`, `otp`. |
| Database | Runs on **MySQL 8 and PostgreSQL**: portable Blueprint types only, JSON columns are `jsonb()`, no MySQL-only SQL. On pgsql `App\Database\CaseInsensitiveQueryBuilder` makes text `=`, `!=`, `IN`, `LIKE` case-insensitive. |
| Primary key | `{singular}_id`, e.g. `order_id`. |
| Foreign key names | End with the key they point to: `user_id`, `owner_user_id`, `referrer_user_id`, `employee_user_id`, `customer_party_id`, `supplier_party_id`, `referred_by_party_id`, `vendor_party_id`. Only `created_by` / `updated_by` are exempt. |
| Audit columns | **Every** application table (not the framework / Passport ones): `created_at`, `updated_at`, `created_by`, `updated_by`. Level-0 tables point to `admins.admin_id`, all others to `users.user_id`. `created_by` is NULL only where sign-up, the system (webhook) or an admin creates the row. |
| Comments | Every table and every column has a DB comment explaining it; names are self-explanatory (`quantity`, `date_of_birth`, `reference_id`, `order_type` …). |
| Dates | `DATETIME`, never `TIMESTAMP` (ends 2038-01-19). Timezone: one source, `config/app.php` → `Asia/Kolkata`; the DB session follows it. |
| Money / quantity | `DECIMAL(12,2)` / `DECIMAL(12,3)`; rates `DECIMAL(5,2)`. |
| Emails & usernames | Never stored with a capital letter. Model: the `App\Traits\LowercaseAttributes` trait trims + lowercases every column in the model's `$lowercase` list on set (`Model::lower()` for lookups). DB: the migration's `$lowercase(table, ...columns)` helper adds a CHECK `MD5(col) = MD5(LOWER(col))` on `users.email` / `users.username`, `admins`, `businesses`, `business_addresses.contact_email`, `parties`, `notifications.recipient` — a raw write with a capital fails (422). |
| Branding | A client shows its own `businesses.name` + `businesses.logo_path` (PNG / JPG / WebP ≤ 1 MB, re-encoded to 256 px WebP, random name, no SVG). The copyright line is always the platform company's: `APP_SETTINGS.brand` (product_name, company_name, website, support_email) set by the super admin, built by `SystemConfig::copyright()`, added by the renderer outside every editable template — no client can change or hide it. |
| Codes | `users.referral_code` (10) and `businesses.business_code` (6) come from the `UniqueCode` trait: random over `ABCDEFGHJKMNPQRSTUVWXYZ23456789`, unique incl. soft-deleted rows, generated on create, any later change throws. `users.referrer_user_id` is set once at sign-up (typed code or `?ref=` link) and never rewritten; nothing is earned for it. |
| Username | `users.username`: every person gets one at sign-up, suggested from the name (`rakesh.sharma`, then `rakesh.sharma2` …; one query, free number picked in memory), editable; 3–30 chars `a-z 0-9 . _`, starts with a letter, no `..`, reserved names (admin, support, root …) refused (`User::USERNAME_RULES`). Sign-in accepts email **or** username (an `@` means email); emails are verified before any client / employee route works. |
| Addresses | Clients and warehouses keep their address in their own columns; a business has `business_addresses` and a customer / supplier has `party_addresses` (any number, billing / delivery flags, one default). |
| Customer lookup | `parties` unique (business_id, phone): the mobile number typed in the client top bar finds exactly one customer. `products` unique (business_id, barcode): one scan finds one product. |
| Returns / exchange / refund | A return is an order (`order_type = return`, `parent_order_id` = the sale) with `return_status` requested → approved → received → refunded / rejected and `refund_method` cash / bank (money-out `payments`), credit_note (`credit_notes`) or exchange (a new sale whose `parent_order_id` is the return uses its value). Supplier returns mirror it on `purchases`. |
| Profit | Booked profit = `subtotal − discount − cost_total − commission_total`; **realised** profit = booked × collected ÷ `grand_total`, net of refunds. Cost, purchase rates, stock value, margin, profit, commission, vendor money and expenses go to the owner, that business's partners and employees whose access has **money** on (e.g. Accounts); every other response never contains them (plan §7 "Access"). |
| Employee sign-in | Business code + email + password: `businesses.business_code` picks the client, so a person working for two clients never sees both in one session. The code is **system-generated** on create (6 random chars, no 0/O/1/I/L), never typed, edited or reused. Owners sign in with email + password. |
| Access | Owner = whole account. `business_users.role` partner = owner-level for that business (not billing, partners, deleting, keys); employee = their `departments.permissions` (areas × none / view / edit / approve + `money`) plus personal `business_users.permissions`. Four departments seeded per client at sign-up (Management, Accounts, Sales counter, Warehouse); the owner edits or adds. Checked by the API on every request, never by the UI alone. |
| Order audit | Every order action (created, held, resumed, line / price / discount change, confirmed, payment, link sent, return step, cancelled, commission set, invoice printed / sent) is a `application_logs` row (`module_name = order`, `business_id`, `record_id` = order id, old → new values); insert-only, shown as the order timeline; commission rows only to money viewers. |
| Referral vs commission | Referral is only recorded: `parties.referred_by_party_id` (like `users.referrer_user_id`), nothing is earned automatically. Commission is set by hand on an order (who + fixed ₹ or % of amount / profit) → one `commissions` row; internal, never printed. |
| Financial year | `clients.fy_start_month` (1–12, starts on the 1st; default April). One `FinancialYear` helper turns a date into its FY (start, end, label) for numbering, reports and "This FY" filters. Changeable only while the client has no numbered document (order, invoice, credit note, purchase), so numbering can never restart or overlap mid-year; after that only the super admin can change it, effective from the next FY start. |
| Currency | `clients.currency_code` (default `INR` for every client); amounts carry no currency column of their own. |
| Templates | Tax invoice, commercial invoice, credit note, every email and every SMS / push text live in `templates`: `client_id` NULL = platform default (super admin, with preview), a client row = its customised copy. Resolve: business choice (`businesses.settings.templates`) → client copy for type + event → platform `is_default`. Never hard-coded in PHP / Blade. |
| Client credentials | A client's own SMS / email / push / gateway keys live in `client_integrations.credentials` (Laravel `encrypted` cast), masked in every response, never logged. Platform secrets stay in `.env`. Never deleted: switched off with `is_active` (payment links and history point to the row); new keys = edit the row. |
| One-time codes | `otps` stores only `code_hash` (HMAC of recipient + type + code) and `verification_signature` (HMAC of recipient + type + the `verification_id` UUID returned at send, unique-indexed for a one-row lookup) — never the code or the id. Two-step actions: send → verify (`verified_at`, the code verifies only its own id) → act (`verification_used_at`, one atomic UPDATE, once, within 10 minutes). |
| Settings rows | `system_configs` has exactly the rows `SystemConfigSeeder` defines (APP_SETTINGS, LOGIN); the admin edits values, never adds or deletes a row — a new setting is a new section inside one of them, added in the seeder. |
| Snapshots | Orders and purchases freeze party + own-business details (incl. addresses) in `party_info` / `business_info` JSON at confirm, like V3 `client_info`; order lines freeze name / HSN / unit. Documents print from snapshots, never from live rows. |
| Delivery | `orders.delivery_method` pickup (default, `shipping_charge` 0) or delivery (needs a delivery address in `party_info`); the charge is prefilled from `businesses.settings.delivery` (`charge`, `free_above`) and editable per order. GST on it at the rate of the main item (composite supply), inside `tax_total`; it is not part of product margin (a courier bill is an expense). On a return it is refunded only if ticked. |
| Held bills | A bill parked at the counter is an `orders` row with `status = draft` (+ optional `hold_label`), no `order_no` and no stock movement; resume re-checks price and stock; confirm gives the number. |
| Document numbers | `financial_year` + `sequence_no` on orders, invoices, credit notes and purchases (unique per business; invoices per type); next = max(sequence_no) + 1 in the **client financial year** under a lock on the `businesses` row, retry once on a unique error; the display number (`INV/2026-27/0001`, a January start prints `INV/2026/0001`) is built from them. Document dates are set by the server; backdating needs Approve. |
| Idempotency | `orders.idempotency_key` and `payments.idempotency_key` (UUID from the app per bill / payment), unique per business: a retried confirm or offline sync returns the first row instead of a second bill or payment. |
| Money integrity | DB CHECKs: `payments.amount > 0`, `orders.paid_amount` between 0 and `grand_total`, `credit_notes.used_amount` between 0 and `amount`. Payments are insert-only: a reversal is a new row with `reversed_payment_id`. A return line points to the sold line (`order_items.parent_order_item_id`); returned qty ≤ sold qty. One invoice per order per type (`invoices` unique (order_id, invoice_type), `status` issued / cancelled). One subscription period per gateway payment (unique `subscription_payment_id`, `gateway_payment_id`). |
| Staff status | `business_users.status` invited → active → disabled, per business (`invite_expires_at`); disabling one business never touches `users.*`. |
| Token binding | `oauth_access_tokens.bound_client_id` = the client an employee signed in to with a business code (NULL = owner mode); `ResolveTenant` never lets one token reach another client. |
| Payment links | `payment_links.client_integration_id` names the gateway account; its webhook is verified with that integration's secret and matched only inside that client. |
| Soft delete | Master data only (users, clients, businesses, warehouses, products, parties, expenses). Transactions are cancelled, never deleted. A deleted product frees its SKU; a deleted user's email stays taken. |
| Model, not `DB::table()` | All queries go through Eloquent models. |

## 2. Hierarchy

```
BASE     sessions (temporary Blade admin) · cache · cache_locks · jobs · failed_jobs
LEVEL 0  admins ─┬─ otps (every one-time code: sign-in, verify, password reset)
                 ├─ system_configs
                 ├─ cron_masters ─► cron_logs (one row per registered cron + every run, scheduled or manual)
                 └─ plans (tier + duration + price, bought per business)
LEVEL 1  users ─┬─ oauth_access_tokens ─► oauth_refresh_tokens (one row per API sign-in + its device / push token; admins too, via an admins-provider app in oauth_clients)
                └─ owns 1 ──► clients ─► templates (client copies; client_id NULL = platform defaults)
LEVEL 2  clients ─► client_integrations (own SMS / email / push / gateway keys, encrypted)
         clients ─► businesses ─┬─ subscriptions ◄── subscription_payments (full payment only)
                                ├─ business_contracts (any number, optional)
                                ├─ business_addresses (billing / delivery)
                                ├─ warehouses
                                └─ business_users ◄── users (partner, or employee in a department)
         clients ─► departments (access sets: areas × level + money)
LEVEL 3  businesses ─► categories ─► products ─► stocks (per warehouse) · product_batches · stock_movements
LEVEL 4  businesses ─► parties (customer / supplier / referrer) ─► party_addresses
                       purchases ─► purchase_items          (supplier → warehouse)
                       orders ─► order_items · invoices     (warehouse → customer, referrer)
                       credit_notes (return / manual, used as payments)
                       payments (part payments for orders / purchases / commissions; cash … gateway, credit_note)
                       commissions (0–1 per order, set by hand) · payment_links (client's gateway)
                       expenses (client-level or per business)
LEVEL 5  application_logs · notifications
```

A user can be a client owner (`clients.owner_user_id`, one account per user) **and** an employee of any business (`business_users`). Super admins are a separate table (`admins`): no public sign-up, reset or user API can ever reach an admin row; their API sign-ins use an app whose provider is `admins`.

## 3. Payments
- **Orders and purchases:** payment can be taken later, in full or in **any number of part payments** — each is a `payments` row (`reference_type` = order / purchase, `reference_id`); `paid_amount` and `payment_status` (unpaid → partial → paid) follow.
- **Subscriptions:** always paid in full through the gateway (`subscription_payments`), never part payments.

## 4. Table reference (generated)

Generated from the live schema in migration order; every column's purpose is its DB comment.

### Base · Framework (Laravel's own tables, no audit columns)

#### 1. `sessions`
Admin panel web sessions, one per browser sign-in; deleted on logout, expiry or admin deactivation

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `id` | varchar(255) |  |  | Session id |
| `user_id` | bigint | yes |  | admins.admin_id signed in (Laravel names it user_id); NULL before sign-in |
| `ip_address` | varchar(45) | yes |  | IP address of the browser |
| `user_agent` | text | yes |  | Browser name and version |
| `payload` | longtext |  |  | Encrypted session data |
| `last_activity` | int |  |  | Unix time of the last request; idle after SESSION_LIFETIME minutes |

Keys: index (last_activity) · index (user_id)

#### 2. `cache`
Cache store when CACHE_STORE=database (Redis in production)

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `key` | varchar(255) |  |  | Cache key |
| `value` | mediumtext |  |  | Serialised value |
| `expiration` | bigint |  |  | Unix time it expires |

Keys: index (expiration)

#### 3. `cache_locks`
Atomic locks of the database cache store

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `key` | varchar(255) |  |  | Lock name |
| `owner` | varchar(255) |  |  | Random owner token of the holder |
| `expiration` | bigint |  |  | Unix time the lock frees itself |

Keys: index (expiration)

#### 4. `jobs`
Database queue: jobs waiting for a worker (Admin -> Queue jobs)

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `id` | bigint |  |  | Primary key |
| `queue` | varchar(255) |  |  | Queue name: default, long ... |
| `payload` | longtext |  |  | Serialised job |
| `attempts` | smallint unsigned |  |  | Tries so far |
| `reserved_at` | int unsigned | yes |  | Unix time a worker took it; NULL = waiting |
| `available_at` | int unsigned |  |  | Unix time it may run |
| `created_at` | int unsigned |  |  | Unix time it was queued |

Keys: index (queue)

#### 5. `failed_jobs`
Jobs that failed every try; retried or deleted at Admin -> Queue jobs, pruned by housekeeping

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `id` | bigint |  |  | Primary key |
| `uuid` | varchar(255) |  |  | Job UUID |
| `connection` | varchar(255) |  |  | Queue connection |
| `queue` | varchar(255) |  |  | Queue name |
| `payload` | longtext |  |  | Serialised job |
| `exception` | longtext |  |  | Exception with stack trace |
| `failed_at` | datetime (default CURRENT_TIMESTAMP) |  |  | When it failed for the last time |

Keys: index (connection, queue, failed_at) · index (failed_at) · unique (uuid)

### Level 0 · Super admin

#### 6. `admins`
Super admin logins for the /admin web panel (created only with php artisan admin:create)

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `admin_id` | bigint |  |  | Primary key |
| `name` | varchar(100) |  |  | Full name |
| `email` | varchar(150) |  |  | Login ID; unique, always lowercase |
| `phone` | varchar(20) | yes |  | Mobile number with country code, for SMS one-time codes |
| `password` | varchar(255) |  |  | Hashed password |
| `is_active` | tinyint(1) (default 1) |  |  | false = cannot log in |
| `email_verified_at` | datetime | yes |  | When the email was verified (emailed link, or php artisan admin:verify); panel pages refuse access while NULL |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint | yes | admins.admin_id | admins.admin_id who created the row; NULL for seeders / console |
| `updated_by` | bigint | yes | admins.admin_id | admins.admin_id who last changed the row |

Keys: unique (email)

#### 7. `otps`
One-time codes (sign-in, verification ...) made by OtpHandler; the code itself is never stored

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `otp_id` | bigint |  |  | Primary key |
| `recipient` | varchar(191) |  |  | Who the code is for: the email (lowercase) or phone the person types back |
| `type` | varchar(30) |  |  | What it is for, one of OtpHandler::TYPES: admin_login, admin_reset_password, user_login, verify_email, verify_phone, reset_password, confirm_action |
| `code_hash` | char(64) |  |  | Hashed code: HMAC-SHA256 of recipient + type + code with the app key; the code (4-10 digits, default 6) is never stored |
| `attempts` | tinyint unsigned (default 0) |  |  | Wrong codes entered against this row |
| `expires_at` | datetime |  |  | Code stops working after this (5 minutes after it was made) |
| `used_at` | datetime | yes |  | When it was used, or cleared because another code of the same recipient and type was used |
| `verification_signature` | char(64) |  |  | Signature of the verification_id (UUID) returned when the code was sent: HMAC-SHA256 of recipient + type + id with the app key; the id itself is never stored |
| `verified_at` | datetime | yes |  | When the right code was entered (used_at is also set when a code is only voided) |
| `verification_used_at` | datetime | yes |  | When step 2 of a two-step action used the verification_id; once, within OtpHandler::VERIFICATION_MINUTES of verified_at |
| `ip_address` | varchar(45) | yes |  | IP address that asked for it |
| `created_at` | datetime | yes |  | When the code was made |
| `updated_at` | datetime | yes |  | When the row last changed |
| `created_by` | bigint | yes |  | Always NULL: asked for before signing in (recipient says who) |
| `updated_by` | bigint | yes |  | Always NULL: changed only by entering a code |

Keys: index (created_at) · index (recipient, type, expires_at) · unique (verification_signature)

#### 8. `system_configs`
Application settings, one row per group (APP_SETTINGS, LOGIN); rows come only from SystemConfigSeeder, the admin edits values, never adds or deletes; cached in Redis; never secrets

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `system_config_id` | bigint |  |  | Primary key |
| `config_key` | varchar(100) |  |  | Setting name, e.g. APP_SETTINGS, LOGIN, SUBSCRIPTION |
| `config_value` | json |  |  | Setting value as JSON |
| `description` | varchar(255) | yes |  | What the setting controls, shown to the admin |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint | yes | admins.admin_id | admins.admin_id who created the row; NULL for seeders / console |
| `updated_by` | bigint | yes | admins.admin_id | admins.admin_id who last changed the row |

Keys: unique (config_key)

#### 9. `cron_masters`
Cron master: one row per registered cron (an Artisan command + when it runs) with cached run totals; every run is a cron_logs row (V3 sys_cron_master)

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `cron_master_id` | bigint |  |  | Primary key |
| `name` | varchar(150) |  |  | Readable name shown in the admin panel |
| `command` | varchar(255) |  |  | Artisan command with its options (never a shell command), e.g. queue:prune-failed --hours=168 |
| `frequency` | enum: daily,weekly,monthly,custom |  |  | How the schedule is described; details in schedule_config |
| `schedule_config` | json |  |  | daily {time}, weekly {days[0-6], time}, monthly {days[1-31], time}, custom {expression} (app timezone) |
| `without_overlapping` | tinyint(1) (default 1) |  |  | true = skip a tick while the previous run is still going |
| `run_in_background` | tinyint(1) (default 1) |  |  | true = run as a separate process so other crons are not held up |
| `is_one_time` | tinyint(1) (default 0) |  |  | true = switch itself off after the first run |
| `is_active` | tinyint(1) (default 1) |  |  | false = paused; the scheduler skips it |
| `total_runs` | int unsigned (default 0) |  |  | Number of finished runs |
| `success_count` | int unsigned (default 0) |  |  | Runs that succeeded |
| `failed_count` | int unsigned (default 0) |  |  | Runs that failed |
| `avg_duration_ms` | decimal(12,2) | yes |  | Average run time in milliseconds |
| `last_run_at` | datetime | yes |  | When it last started |
| `last_status` | enum: running,success,failed,stopped | yes |  | Outcome of the last run |
| `last_duration_ms` | int unsigned | yes |  | Duration of the last run in milliseconds |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint | yes | admins.admin_id | admins.admin_id who created the row; NULL for seeders / console |
| `updated_by` | bigint | yes | admins.admin_id | admins.admin_id who last changed the row |
| `deleted_at` | datetime | yes |  | Soft delete: removed from the registry, history kept |

Keys: index (is_active)

#### 10. `cron_logs`
Every command run, by the schedule or by hand from the admin panel, with output (V3 sys_cron_logs)

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `cron_log_id` | bigint |  |  | Primary key |
| `cron_master_id` | bigint | yes | cron_masters.cron_master_id | cron_masters.cron_master_id; NULL = ad-hoc command run from the admin panel |
| `command` | varchar(255) |  |  | Command exactly as it ran |
| `trigger_type` | enum: schedule,manual |  |  | schedule = by the cron, manual = Run from the admin panel |
| `status` | enum: queued,running,success,failed,stopped (default queued) |  |  | queued (manual, waiting for a worker) -> running -> success / failed; stopped = ended by an admin |
| `pid` | int unsigned | yes |  | OS process id while a manual run is going, so the admin panel can stop it |
| `started_at` | datetime | yes |  | When it started |
| `finished_at` | datetime | yes |  | When it finished |
| `duration_ms` | int unsigned | yes |  | Run time in milliseconds |
| `memory_mb` | decimal(8,2) | yes |  | Peak memory of the run process in MB (manual runs) |
| `output` | mediumtext | yes |  | Console output, last 64 KB |
| `error_text` | text | yes |  | Exception message when it failed |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint | yes | admins.admin_id | admins.admin_id who created the row; NULL for seeders / console |
| `updated_by` | bigint | yes | admins.admin_id | admins.admin_id who last changed the row |

Keys: index (created_at) · index (cron_master_id, cron_log_id) · index (status, created_at)

#### 11. `plans`
Subscription plans, bought per business; one row = tier + duration + price (INR)

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `plan_id` | bigint |  |  | Primary key |
| `plan_name` | varchar(50) |  |  | Tier name, e.g. Base, Silver, Platinum |
| `duration_months` | tinyint unsigned |  |  | Validity in months: 1, 3, 6, 12, 24 or 48 |
| `price` | decimal(10,2) |  |  | Price in INR |
| `strike_price` | decimal(10,2) | yes |  | Crossed-out original price shown next to the price |
| `max_users` | smallint unsigned | yes |  | Employees allowed in the business; NULL = unlimited |
| `max_warehouses` | smallint unsigned | yes |  | Warehouses allowed in the business; NULL = unlimited |
| `features` | json | yes |  | Any other limit / switch as JSON, e.g. {"sms_per_month": 500} |
| `is_active` | tinyint(1) (default 1) |  |  | false = hidden from sale |
| `sort_order` | tinyint unsigned (default 0) |  |  | Display order on the pricing page |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint | yes | admins.admin_id | admins.admin_id who created the row; NULL for seeders / console |
| `updated_by` | bigint | yes | admins.admin_id | admins.admin_id who last changed the row |

Keys: unique (plan_name, duration_months)

### Level 1 · User → Client (and API sign-ins)

#### 12. `users`
One login per person: owns a client account (clients.owner_user_id) and/or works in businesses (business_users)

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `user_id` | bigint |  |  | Primary key |
| `name` | varchar(100) |  |  | Full name |
| `email` | varchar(150) |  |  | Login ID; required, unique, always lowercase |
| `username` | varchar(30) |  |  | Second login ID: suggested from the name at sign-up (rakesh.sharma), editable; a-z 0-9 . _, starts with a letter, always lowercase |
| `phone` | varchar(20) | yes |  | Mobile number for contact, SMS and WhatsApp |
| `date_of_birth` | date | yes |  | Birthday, for greetings and offers |
| `gender` | enum: male,female,other | yes |  | Gender |
| `anniversary_date` | date | yes |  | Anniversary, for greetings and offers |
| `password` | varchar(255) |  |  | Hashed password; the plain password is never stored |
| `referral_code` | varchar(10) |  |  | Auto-generated 10-character code this user shares to refer others |
| `referrer_user_id` | bigint | yes | users.user_id | users.user_id whose referral code was used at sign-up |
| `is_active` | tinyint(1) (default 1) |  |  | false = blocked from logging in |
| `email_verified_at` | datetime | yes |  | When the email was verified; client/employee APIs refuse access while NULL |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint | yes | users.user_id | users.user_id who created the row; NULL when created by sign-up, the system or an admin |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |
| `deleted_at` | datetime | yes |  | Soft delete: hidden, kept for history |

Keys: unique (email) · unique (referral_code) · unique (username)

#### 13. `oauth_clients`
OAuth apps (Passport clients): the personal access client used by /api/v1/auth/login, plus apps managed at Admin -> Apps

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `id` | char(36) |  |  | Client id (UUID) |
| `owner_type` | varchar(255) | yes |  | Model class owning the app (Passport); NULL = platform app |
| `owner_id` | bigint | yes |  | Id of that owner |
| `name` | varchar(255) |  |  | App name shown in Admin -> Apps |
| `secret` | varchar(255) | yes |  | Hashed client secret; NULL for a public client |
| `provider` | varchar(255) | yes |  | Who signs in through it: users (client / employee apps) or admins (admin app); a token works only on its own guard |
| `redirect_uris` | text |  |  | JSON list of allowed redirect URIs |
| `grant_types` | text |  |  | JSON list of grant types this client may use |
| `revoked` | tinyint(1) |  |  | true = switched off |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |

Keys: index (owner_type, owner_id)

#### 14. `oauth_access_tokens`
API sign-ins of users and admins (Passport access tokens), one per login per device, with that device and its push token; there is no separate devices table

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `id` | char(80) |  |  | Token id |
| `user_id` | bigint | yes |  | Who signed in: users.user_id, or admins.admin_id when the issuing app's provider is admins |
| `client_id` | char(36) |  |  | oauth_clients.id that issued it |
| `bound_client_id` | bigint | yes |  | clients.client_id an employee signed in to with a business code; NULL = owner mode of the user's own client; one token never spans two clients |
| `name` | varchar(255) | yes |  | Token name |
| `scopes` | text | yes |  | JSON list of scopes |
| `device_id` | varchar(191) | yes |  | Id the app gives its device, so a new login on it replaces the old one |
| `device_type` | enum: android,ios,web | yes |  | Kind of device |
| `device_name` | varchar(100) | yes |  | Phone / browser name, shown in Signed-in devices |
| `push_token` | varchar(255) | yes |  | FCM token of this device; push goes to the live sign-ins of the person (user or admin) |
| `revoked` | tinyint(1) |  |  | true = signed out |
| `created_at` | datetime | yes |  | When the user signed in |
| `updated_at` | datetime | yes |  | When the row last changed |
| `expires_at` | datetime | yes |  | Access ends after this (15 minutes; renewed by refresh) |

Keys: index (device_id) · index (user_id)

#### 15. `oauth_refresh_tokens`
Refresh tokens of API sign-ins; last SESSION_LIFETIME minutes idle, renewed on every refresh

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `id` | char(80) |  |  | Refresh token id |
| `access_token_id` | char(80) |  |  | oauth_access_tokens.id it renews |
| `revoked` | tinyint(1) |  |  | true = used or signed out |
| `expires_at` | datetime | yes |  | Stops working after this |

Keys: index (access_token_id)

#### 16. `clients`
The paying account (tenant) of one user: account-level settings only; names, GST and addresses live on users and businesses

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `client_id` | bigint |  |  | Primary key |
| `owner_user_id` | bigint |  | users.user_id | users.user_id owning this account; unique, so one account per user (stops repeated free trials) |
| `currency_code` | char(3) (default INR) |  |  | ISO currency of every amount of this client; INR for all clients today |
| `fy_start_month` | tinyint unsigned (default 4) |  |  | Month the financial year starts (1-12, always on the 1st); 4 = 1 April - 31 March; changeable only before the first numbered document |
| `status` | enum: active,suspended (default active) |  |  | suspended = blocked by the super admin |
| `trial_used` | tinyint(1) (default 0) |  |  | true once the one free trial has been given (first business) |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint | yes | users.user_id | users.user_id who created the row; NULL when created by sign-up, the system or an admin |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |
| `deleted_at` | datetime | yes |  | Soft delete: hidden, kept for history |

Keys: unique (owner_user_id)

#### 17. `templates`
Document, email, SMS and push templates; client_id NULL = platform default set by the super admin

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `template_id` | bigint |  |  | Primary key |
| `client_id` | bigint | yes | clients.client_id | clients.client_id owning a customised copy; NULL = platform template |
| `parent_template_id` | bigint | yes | templates.template_id | templates.template_id of the platform template this copy started from |
| `template_type` | enum: tax_invoice,commercial_invoice,credit_note,email,sms,push |  |  | What it renders |
| `event_key` | varchar(50) |  |  | Event it serves (order_confirmed, payment_link, otp ...); "document" for invoice / credit-note designs |
| `name` | varchar(100) |  |  | Name shown in pickers, e.g. Classic GST invoice |
| `subject` | varchar(200) | yes |  | Email subject / push title; placeholders allowed |
| `body` | mediumtext |  |  | HTML (documents, email) or plain text (SMS, push) with {{placeholders}} |
| `dlt_template_id` | varchar(30) | yes |  | India DLT template id an SMS text is registered under |
| `is_default` | tinyint(1) (default 0) |  |  | Platform template used when a client has no choice / copy of this type + event |
| `is_active` | tinyint(1) (default 1) |  |  | false = hidden from pickers, never used |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint | yes | users.user_id | users.user_id who created the row; NULL when created by sign-up, the system or an admin |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |

Keys: index (template_type, event_key, client_id)

### Level 2 · Business

#### 18. `businesses`
A client's shops; each business has its own subscription

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `business_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | clients.client_id | clients.client_id owning the business |
| `name` | varchar(150) |  |  | Business / shop name |
| `logo_path` | varchar(255) | yes |  | Business logo (PNG / JPG / WebP, max 1 MB, re-encoded to 256 px WebP, random file name); shown in the app header, on invoices and in emails; NULL = initials |
| `business_code` | varchar(10) |  |  | System-generated on create, never typed or changed, never reused: 6 random chars without 0/O/1/I/L (e.g. SHM7K2); employees sign in with it + email + password |
| `business_type` | varchar(30) |  |  | Kind of business (pharmacy, general, electrical, furniture, cafe, other); drives defaults |
| `email` | varchar(150) | yes |  | Default business email, always lowercase |
| `phone` | varchar(20) | yes |  | Default business phone |
| `gstin` | varchar(15) | yes |  | Business GST number, printed on tax invoices |
| `started_on` | date | yes |  | When the business started |
| `subscription_ends_at` | datetime | yes |  | End of the current subscription period; copied from subscriptions for a fast check |
| `settings` | json | yes |  | JSON options: prices_include_tax, allow_negative_stock, invoice footer, delivery {charge, free_above} ... |
| `is_active` | tinyint(1) (default 1) |  |  | false = business switched off |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint |  | users.user_id | users.user_id who created the row |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |
| `deleted_at` | datetime | yes |  | Soft delete: hidden, kept for history |

Keys: unique (business_code)

#### 19. `client_integrations`
A client's own SMS / email / push / payment-gateway account; secrets encrypted, never logged or returned

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `client_integration_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | clients.client_id | clients.client_id |
| `business_id` | bigint | yes | businesses.business_id | businesses.business_id when only one business uses it (e.g. its own bank account); NULL = all businesses |
| `channel` | enum: sms,email,push,payment |  |  | What it is used for |
| `provider` | varchar(30) |  |  | msg91, twilio, gupshup, smtp, ses, fcm, razorpay, phonepe |
| `credentials` | text |  |  | Encrypted JSON (Laravel encrypted cast) of keys / secrets; masked in every response |
| `settings` | json | yes |  | Non-secret options: sender id, from name / address, mode sandbox / live |
| `is_active` | tinyint(1) (default 0) |  |  | true = used instead of the platform default for this channel |
| `last_tested_at` | datetime | yes |  | When "Send test" last ran |
| `last_test_error` | varchar(255) | yes |  | NULL = last test passed |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint |  | users.user_id | users.user_id who created the row |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |

Keys: index (client_id, channel, is_active)

#### 20. `subscription_payments`
Gateway payments for a business subscription; always paid in full

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `subscription_payment_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | clients.client_id | clients.client_id paying |
| `business_id` | bigint |  | businesses.business_id | businesses.business_id the plan is bought for |
| `plan_id` | bigint |  | plans.plan_id | plans.plan_id bought |
| `gateway` | varchar(20) |  |  | Payment gateway: razorpay, paypal (later phonepe, paytm) |
| `gateway_order_id` | varchar(100) |  |  | Order ID created at the gateway |
| `gateway_payment_id` | varchar(100) | yes |  | Payment ID returned by the gateway on success; unique, so one payment never counts twice |
| `amount` | decimal(10,2) |  |  | Amount charged |
| `currency` | char(3) (default INR) |  |  | ISO currency code |
| `payment_status` | enum: created,paid,failed,refunded (default created) |  |  | created -> paid / failed; refunded later if returned |
| `gateway_response` | json | yes |  | Last verified gateway payload, kept as proof |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint | yes | users.user_id | users.user_id who created the row; NULL when created by sign-up, the system or an admin |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |

Keys: unique (gateway, gateway_order_id) · unique (gateway_payment_id)

#### 21. `subscriptions`
Subscription periods of a business: trial, purchase, renewal

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `subscription_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | clients.client_id | clients.client_id |
| `business_id` | bigint |  | businesses.business_id | businesses.business_id subscribed |
| `plan_id` | bigint |  | plans.plan_id | plans.plan_id whose limits apply (the trial uses the plan set in the SUBSCRIPTION config) |
| `subscription_payment_id` | bigint | yes | subscription_payments.subscription_payment_id | subscription_payments.subscription_payment_id that paid it; NULL for the free trial |
| `subscription_status` | enum: trial,active,expired,cancelled |  |  | trial / active / expired / cancelled |
| `starts_at` | datetime |  |  | Period start; a renewal starts at the previous ends_at, so no paid days are lost |
| `ends_at` | datetime |  |  | Period end |
| `amount_paid` | decimal(10,2) (default 0.00) |  |  | Amount paid for this period (plan prices can change later) |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint | yes | users.user_id | users.user_id who created the row; NULL when created by sign-up, the system or an admin |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |

Keys: index (business_id, ends_at) · unique (subscription_payment_id)

#### 22. `business_contracts`
Optional signed contracts of a business; any number per business

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `business_contract_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | clients.client_id | clients.client_id |
| `business_id` | bigint |  | businesses.business_id | businesses.business_id the contract belongs to |
| `contract_title` | varchar(150) |  |  | What the contract is, e.g. Service agreement 2026 |
| `contract_file_path` | varchar(255) |  |  | Stored path of the contract PDF (private file, never a URL) |
| `signed_on` | date | yes |  | Date it was signed; NULL = not signed yet |
| `valid_until` | date | yes |  | Expiry date, if any |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint |  | users.user_id | users.user_id who created the row |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |

#### 23. `business_addresses`
Billing and delivery addresses of a business, each with its own contact email and phone

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `business_address_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | clients.client_id | clients.client_id |
| `business_id` | bigint |  | businesses.business_id | businesses.business_id |
| `address_type` | enum: billing,delivery |  |  | billing or delivery address |
| `contact_email` | varchar(150) | yes |  | Email for this address, always lowercase; falls back to businesses.email |
| `contact_phone` | varchar(20) | yes |  | Phone for this address; falls back to businesses.phone |
| `address_line1` | varchar(191) |  |  | Building, street |
| `address_line2` | varchar(191) | yes |  | Area, landmark |
| `city` | varchar(100) |  |  | City |
| `state_code` | char(2) | yes |  | GST state code: same state = CGST+SGST, other state = IGST |
| `pincode` | varchar(10) | yes |  | PIN code |
| `country_code` | char(2) (default IN) |  |  | ISO country code |
| `is_default` | tinyint(1) (default 0) |  |  | Default address of its type |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint |  | users.user_id | users.user_id who created the row |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |

Keys: index (business_id, address_type)

#### 24. `warehouses`
Stock locations (shop counter, godowns) of a business; "Main" is created with every business

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `warehouse_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | clients.client_id | clients.client_id |
| `business_id` | bigint |  | businesses.business_id | businesses.business_id |
| `name` | varchar(100) |  |  | Warehouse name, e.g. Shop counter, Godown Sector 5 |
| `address_line1` | varchar(191) | yes |  | Building, street |
| `address_line2` | varchar(191) | yes |  | Area, landmark |
| `city` | varchar(100) | yes |  | City |
| `state_code` | char(2) | yes |  | GST state code |
| `pincode` | varchar(10) | yes |  | PIN code |
| `is_default` | tinyint(1) (default 0) |  |  | Default warehouse used when none is chosen |
| `is_active` | tinyint(1) (default 1) |  |  | false = warehouse switched off |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint |  | users.user_id | users.user_id who created the row |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |
| `deleted_at` | datetime | yes |  | Soft delete: hidden, kept for history |

Keys: unique (business_id, name)

#### 25. `departments`
Access sets of a client: which areas a person works in and at what level; Management, Accounts, Sales counter, Warehouse seeded

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `department_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | clients.client_id | clients.client_id |
| `name` | varchar(50) |  |  | Shown in the employee list, e.g. Sales counter, Warehouse, Accounts |
| `permissions` | json |  |  | {"areas": {"sales": "edit", "stock": "view", ...}, "money": false}; levels none / view / edit / approve |
| `is_system` | tinyint(1) (default 0) |  |  | One of the four seeded departments: editable, never deleted |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint | yes | users.user_id | users.user_id who created the row; NULL when created by sign-up, the system or an admin |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |

Keys: unique (client_id, name)

#### 26. `business_users`
People who work in a business; one user can work in many businesses, with access in each

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `business_user_id` | bigint |  |  | Primary key |
| `business_id` | bigint |  | businesses.business_id | businesses.business_id |
| `user_id` | bigint |  | users.user_id | users.user_id of the employee |
| `role` | enum: partner,employee |  |  | partner = owner-level incl. money data, minus billing / partners / deleting / keys; employee = access from department_id (+ permissions). The owner (clients.owner_user_id) is never listed here |
| `department_id` | bigint | yes | departments.department_id | departments.department_id giving an employee their access; NULL for partners |
| `permissions` | json | yes |  | Personal changes on top of the department, same shape; NULL = exactly the department |
| `status` | enum: invited,active,disabled (default invited) |  |  | invited = waiting for the person to accept while signed in; disabled = no access to this business only (users.is_active untouched) |
| `invite_expires_at` | datetime | yes |  | Invited: the invite stops working after this (7 days) |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint |  | users.user_id | users.user_id who created the row |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |

Keys: unique (business_id, user_id)

### Level 3 · Catalogue & stock

#### 27. `categories`
Product categories of a business

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `category_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | clients.client_id | clients.client_id |
| `business_id` | bigint |  | businesses.business_id | businesses.business_id |
| `name` | varchar(100) |  |  | Category name, unique within the business |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint |  | users.user_id | users.user_id who created the row |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |

Keys: unique (business_id, name)

#### 28. `products`
Product catalogue of a business

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `product_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | clients.client_id | clients.client_id |
| `business_id` | bigint |  | businesses.business_id | businesses.business_id |
| `category_id` | bigint | yes | categories.category_id | categories.category_id |
| `name` | varchar(150) |  |  | Product name |
| `sku` | varchar(50) | yes |  | The business's own product code, unique within the business; cleared on delete so it can be reused |
| `barcode` | varchar(50) | yes |  | Barcode scanned at billing / receiving: the maker's EAN / UPC, or one generated here (EAN-13 starting 2, from product_id) for printing labels |
| `hsn_code` | varchar(10) | yes |  | GST HSN code printed on invoices |
| `unit` | varchar(10) |  |  | Unit of measure: pcs, kg, ltr, strip, box ... |
| `cost_price` | decimal(12,2) (default 0.00) |  |  | Real cost: weighted average of landed costs, updated on every purchase receipt |
| `sale_price` | decimal(12,2) (default 0.00) |  |  | Selling price |
| `mrp` | decimal(12,2) | yes |  | Maximum retail price |
| `tax_rate` | decimal(5,2) (default 0.00) |  |  | GST percent (0, 5, 12, 18, 28) |
| `total_stock_quantity` | decimal(12,3) (default 0.000) |  |  | Stock across all warehouses (sum of stocks.quantity), kept in sync in the same transaction |
| `track_batch` | tinyint(1) (default 0) |  |  | true = batch number and expiry tracked (medicines) |
| `is_active` | tinyint(1) (default 1) |  |  | false = hidden from billing |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint |  | users.user_id | users.user_id who created the row |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |
| `deleted_at` | datetime | yes |  | Soft delete: hidden, kept for history |

Keys: index (business_id, name) · unique (business_id, barcode) · unique (business_id, sku)

#### 29. `stocks`
Stock of each product in each warehouse; one row per warehouse x product, created when the product is registered

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `stock_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | clients.client_id | clients.client_id |
| `business_id` | bigint |  | businesses.business_id | businesses.business_id |
| `warehouse_id` | bigint |  | warehouses.warehouse_id | warehouses.warehouse_id |
| `product_id` | bigint |  | products.product_id | products.product_id |
| `quantity` | decimal(12,3) (default 0.000) |  |  | Quantity on hand in this warehouse |
| `low_stock_quantity` | decimal(12,3) (default 0.000) |  |  | Warning level for this warehouse |
| `is_low_stock` | tinyint(1) | yes |  | Calculated by the database: quantity <= low_stock_quantity |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint |  | users.user_id | users.user_id who created the row |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |

Keys: index (business_id, is_low_stock) · unique (warehouse_id, product_id)

#### 30. `product_batches`
Batches with expiry and exact cost, for products with track_batch = true; one batch can be split across warehouses

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `product_batch_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | clients.client_id | clients.client_id |
| `business_id` | bigint |  | businesses.business_id | businesses.business_id |
| `warehouse_id` | bigint |  | warehouses.warehouse_id | warehouses.warehouse_id holding this part of the batch |
| `product_id` | bigint |  | products.product_id | products.product_id |
| `batch_number` | varchar(50) |  |  | Batch number printed on the pack |
| `expiry_date` | date | yes |  | Expiry date, for the expiring-soon warning |
| `quantity` | decimal(12,3) (default 0.000) |  |  | Quantity of this batch in this warehouse |
| `unit_cost` | decimal(12,2) (default 0.00) |  |  | Exact landed cost of one unit of this batch |
| `mrp` | decimal(12,2) | yes |  | MRP of this batch (can differ between batches) |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint |  | users.user_id | users.user_id who created the row |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |

Keys: index (business_id, expiry_date) · unique (product_id, warehouse_id, batch_number)

#### 31. `stock_movements`
Ledger of every stock in / out per warehouse; rows are never edited

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `stock_movement_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | clients.client_id | clients.client_id |
| `business_id` | bigint |  | businesses.business_id | businesses.business_id |
| `warehouse_id` | bigint |  | warehouses.warehouse_id | warehouses.warehouse_id where stock moved |
| `product_id` | bigint |  | products.product_id | products.product_id |
| `product_batch_id` | bigint | yes | product_batches.product_batch_id | product_batches.product_batch_id, for batch-tracked products |
| `movement_type` | enum: opening,purchase,sale,purchase_return,sale_return,adjustment,transfer_out,transfer_in |  |  | Why stock moved; a warehouse-to-warehouse move is a transfer_out + transfer_in pair |
| `quantity` | decimal(12,3) |  |  | Signed quantity: + in, - out |
| `balance_quantity` | decimal(12,3) |  |  | Stock in this warehouse after this movement |
| `unit_cost` | decimal(12,2) |  |  | Cost of one unit in this movement, for stock valuation |
| `reference_type` | varchar(20) | yes |  | Document that caused it: order, purchase, stock_movement (transfer pair) |
| `reference_id` | bigint | yes |  | ID of that document |
| `remarks` | varchar(255) | yes |  | Reason, e.g. damaged in transit |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint |  | users.user_id | users.user_id who created the row |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |

Keys: index (business_id, product_id, created_at)

### Level 4 · Trade

#### 32. `parties`
Customers, suppliers and referrers of a business in one table; one party can hold several roles

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `party_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | clients.client_id | clients.client_id |
| `business_id` | bigint |  | businesses.business_id | businesses.business_id |
| `is_customer` | tinyint(1) (default 0) |  |  | true = buys from the business |
| `is_supplier` | tinyint(1) (default 0) |  |  | true = sells to the business |
| `is_referrer` | tinyint(1) (default 0) |  |  | true = refers customers or receives commission on orders (electrician, doctor, agent) |
| `name` | varchar(150) |  |  | Party name |
| `phone` | varchar(20) | yes |  | Phone |
| `email` | varchar(150) | yes |  | Email, always lowercase |
| `gstin` | varchar(15) | yes |  | GST number of the party |
| `balance_amount` | decimal(12,2) (default 0.00) |  |  | Running dues (khata): + party owes the business, - business owes the party |
| `referred_by_party_id` | bigint | yes | parties.party_id | parties.party_id who referred this customer; recorded only (like users.referrer_user_id), earns nothing automatically |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint |  | users.user_id | users.user_id who created the row |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |
| `deleted_at` | datetime | yes |  | Soft delete: hidden, kept for history |

Keys: index (business_id, name) · unique (business_id, phone)

#### 33. `party_addresses`
Billing / delivery addresses of a customer or supplier; one default per party

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `party_address_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | clients.client_id | clients.client_id |
| `business_id` | bigint |  | businesses.business_id | businesses.business_id |
| `party_id` | bigint |  | parties.party_id | parties.party_id |
| `label` | varchar(30) | yes |  | Home, Office, Clinic ... |
| `contact_phone` | varchar(20) | yes |  | Phone for delivery at this address, when not the party phone |
| `address_line1` | varchar(191) |  |  | Building, street |
| `address_line2` | varchar(191) | yes |  | Area, landmark |
| `city` | varchar(100) |  |  | City |
| `state_code` | char(2) | yes |  | GST state code: decides CGST+SGST or IGST |
| `pincode` | varchar(10) | yes |  | PIN code |
| `country_code` | char(2) (default IN) |  |  | ISO country code; non-IN = export |
| `is_billing` | tinyint(1) (default 1) |  |  | Can be used as billing address |
| `is_delivery` | tinyint(1) (default 1) |  |  | Can be used as delivery address |
| `is_default` | tinyint(1) (default 0) |  |  | Preselected on a new order; one per party (enforced in PartyService) |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint |  | users.user_id | users.user_id who created the row |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |

Keys: index (party_id, is_default)

#### 34. `purchases`
Purchases from suppliers (procurement) and purchase returns

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `purchase_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | clients.client_id | clients.client_id |
| `business_id` | bigint |  | businesses.business_id | businesses.business_id |
| `supplier_party_id` | bigint |  | parties.party_id | parties.party_id of the supplier |
| `warehouse_id` | bigint |  | warehouses.warehouse_id | warehouses.warehouse_id receiving the goods |
| `purchase_type` | enum: purchase,return (default purchase) |  |  | purchase or a return to the supplier |
| `parent_purchase_id` | bigint | yes | purchases.purchase_id | purchases.purchase_id this return belongs to |
| `purchase_no` | varchar(30) | yes |  | Purchase number, per business per financial year; given on confirm, so a cancelled draft never uses one up |
| `supplier_invoice_no` | varchar(50) | yes |  | The supplier's own bill number |
| `purchase_date` | date |  |  | Purchase date |
| `status` | enum: draft,ordered,received,cancelled (default draft) |  |  | draft -> ordered -> received (stock comes in) / cancelled |
| `return_status` | enum: requested,sent,refunded,rejected | yes |  | Returns only: requested -> sent (stock out) -> refunded (money or vendor credit back) / rejected |
| `refund_method` | enum: cash,bank,vendor_credit | yes |  | Returns only: how the supplier pays back; vendor_credit = lowers what the business owes (parties.balance_amount) |
| `party_info` | json | yes |  | Supplier details frozen when ordered (name, phone, gstin, address) |
| `business_info` | json | yes |  | Own business details frozen when ordered (name, gstin, address) |
| `subtotal` | decimal(12,2) (default 0.00) |  |  | Sum of line totals before discount and tax |
| `discount_amount` | decimal(12,2) (default 0.00) |  |  | Discount on the whole purchase |
| `other_charges_amount` | decimal(12,2) (default 0.00) |  |  | Freight, loading etc.; spread into each line's landed cost |
| `tax_total` | decimal(12,2) (default 0.00) |  |  | Total GST |
| `grand_total` | decimal(12,2) (default 0.00) |  |  | Amount payable to the supplier |
| `paid_amount` | decimal(12,2) (default 0.00) |  |  | Paid so far (sum of payments) |
| `payment_status` | enum: unpaid,partial,paid (default unpaid) |  |  | unpaid / partial / paid |
| `remarks` | varchar(255) | yes |  | Free-text remarks |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint |  | users.user_id | users.user_id who created the row |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |
| `financial_year` | smallint unsigned | yes |  | Start year of the client financial year the number belongs to (2026 = 2026-27); fixed at numbering, never recomputed |
| `sequence_no` | int unsigned | yes |  | Numeric part of the document number inside that financial year; next = max + 1 |

Keys: index (business_id, purchase_date) · index (business_id, supplier_party_id) · unique (business_id, financial_year, sequence_no) · unique (business_id, purchase_no)

#### 35. `purchase_items`
Lines of a purchase

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `purchase_item_id` | bigint |  |  | Primary key |
| `purchase_id` | bigint |  | purchases.purchase_id | purchases.purchase_id |
| `product_id` | bigint |  | products.product_id | products.product_id |
| `batch_number` | varchar(50) | yes |  | Batch number, for batch-tracked products |
| `expiry_date` | date | yes |  | Batch expiry date |
| `quantity` | decimal(12,3) |  |  | Quantity bought |
| `unit_price` | decimal(12,2) |  |  | Price per unit from the supplier |
| `tax_rate` | decimal(5,2) (default 0.00) |  |  | GST percent |
| `tax_amount` | decimal(12,2) (default 0.00) |  |  | GST on this line |
| `line_total` | decimal(12,2) |  |  | quantity x unit_price |
| `landed_cost` | decimal(12,2) (default 0.00) |  |  | Real cost of one unit incl. its share of other charges; feeds products.cost_price |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint |  | users.user_id | users.user_id who created the row |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |

#### 36. `orders`
Sales (and quotations as draft) and sale returns; payment can be taken later, in full or in parts

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `order_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | clients.client_id | clients.client_id |
| `business_id` | bigint |  | businesses.business_id | businesses.business_id |
| `customer_party_id` | bigint | yes | parties.party_id | parties.party_id of the customer; NULL = walk-in |
| `warehouse_id` | bigint |  | warehouses.warehouse_id | warehouses.warehouse_id the goods leave from |
| `order_type` | enum: sale,return (default sale) |  |  | sale or a return from the customer |
| `parent_order_id` | bigint | yes | orders.order_id | Return: the sale it returns; exchange sale: the return whose value it uses |
| `order_no` | varchar(30) | yes |  | Order number, per business per financial year; given on confirm, so a held / abandoned draft never uses one up |
| `hold_label` | varchar(30) | yes |  | Held bill: short tag to find it again (Token 7, Blue shirt) when there is no customer yet |
| `order_date` | date |  |  | Order date |
| `status` | enum: draft,confirmed,cancelled (default draft) |  |  | draft (held bill at the counter, or a quotation; stock not reserved) -> confirmed (stock goes out) / cancelled |
| `return_status` | enum: requested,approved,received,refunded,rejected | yes |  | Returns only: requested -> approved -> received (stock back) -> refunded (cash / bank / credit note / exchange done) / rejected |
| `refund_method` | enum: cash,bank,credit_note,exchange | yes |  | Returns only: cash / bank = money-out payments, credit_note = credit_notes row, exchange = value used on a new sale (parent_order_id) |
| `return_reason` | varchar(100) | yes |  | Returns only: damaged, wrong item, not needed, expired ... |
| `payment_status` | enum: unpaid,partial,paid (default unpaid) |  |  | unpaid / partial / paid; paid makes the commission payable |
| `party_info` | json | yes |  | Customer details frozen at confirm (name, phone, gstin, billing + delivery address); NULL = walk-in |
| `business_info` | json | yes |  | Own business details frozen at confirm; invoices print from these, never from live rows |
| `delivery_method` | enum: pickup,delivery (default pickup) |  |  | pickup = customer takes it (no charge); delivery = the business delivers to the delivery address in party_info |
| `subtotal` | decimal(12,2) (default 0.00) |  |  | Sum of line totals before order discount and tax |
| `discount_amount` | decimal(12,2) (default 0.00) |  |  | Discount on the whole order |
| `shipping_charge` | decimal(12,2) (default 0.00) |  |  | Delivery charge before GST; 0 for pickup; prefilled from businesses.settings.delivery, editable per order; GST on it at the main item rate is in tax_total |
| `tax_total` | decimal(12,2) (default 0.00) |  |  | Total GST |
| `round_off_amount` | decimal(12,2) (default 0.00) |  |  | Rounding to the nearest rupee |
| `grand_total` | decimal(12,2) (default 0.00) |  |  | Amount payable: subtotal - discount_amount + shipping_charge + tax_total + round_off_amount |
| `paid_amount` | decimal(12,2) (default 0.00) |  |  | Received so far (sum of payments) |
| `cost_total` | decimal(12,2) (default 0.00) |  |  | Total cost of goods sold; margin = subtotal - discount_amount - cost_total |
| `commission_total` | decimal(12,2) (default 0.00) |  |  | Commission set on this order (commissions.commission_amount); internal, never printed |
| `remarks` | varchar(255) | yes |  | Free-text remarks |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint |  | users.user_id | users.user_id who created the row |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |
| `financial_year` | smallint unsigned | yes |  | Start year of the client financial year the number belongs to (2026 = 2026-27); fixed at numbering, never recomputed |
| `sequence_no` | int unsigned | yes |  | Numeric part of the document number inside that financial year; next = max + 1 |
| `idempotency_key` | varchar(36) | yes |  | UUID sent by the app per bill; a retried confirm (network drop, offline sync) finds the first order instead of creating a second |

Keys: index (business_id, created_by) · index (business_id, customer_party_id) · index (business_id, order_date) · index (business_id, status) · index (client_id, order_date) · unique (business_id, financial_year, sequence_no) · unique (business_id, idempotency_key) · unique (business_id, order_no)

#### 37. `order_items`
Lines of an order

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `order_item_id` | bigint |  |  | Primary key |
| `order_id` | bigint |  | orders.order_id | orders.order_id |
| `product_id` | bigint |  | products.product_id | products.product_id |
| `product_batch_id` | bigint | yes | product_batches.product_batch_id | product_batches.product_batch_id sold from |
| `product_name` | varchar(150) |  |  | Product name frozen at sale |
| `hsn_code` | varchar(10) | yes |  | HSN code frozen at sale |
| `unit` | varchar(10) |  |  | Unit frozen at sale |
| `quantity` | decimal(12,3) |  |  | Quantity sold |
| `unit_price` | decimal(12,2) |  |  | Selling price per unit |
| `discount_amount` | decimal(12,2) (default 0.00) |  |  | Discount on this line |
| `tax_rate` | decimal(5,2) (default 0.00) |  |  | GST percent |
| `tax_amount` | decimal(12,2) (default 0.00) |  |  | GST on this line |
| `line_total` | decimal(12,2) |  |  | quantity x unit_price - discount_amount |
| `unit_cost` | decimal(12,2) (default 0.00) |  |  | Cost of one unit at the moment of sale, for margin |
| `parent_order_item_id` | bigint | yes | order_items.order_item_id | Return lines: the sold line returned; total returned qty never exceeds it, refund priced from its net price |
| `is_restocked` | tinyint(1) (default 1) |  |  | Return lines: false = damaged / expired, written off instead of going back to stock |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint |  | users.user_id | users.user_id who created the row |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |

#### 38. `invoices`
Tax and commercial (export) invoices of an order; details come from the order snapshot

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `invoice_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | clients.client_id | clients.client_id |
| `business_id` | bigint |  | businesses.business_id | businesses.business_id |
| `order_id` | bigint |  | orders.order_id | orders.order_id invoiced |
| `invoice_type` | enum: tax,commercial |  |  | tax (GST invoice) or commercial (export) |
| `invoice_no` | varchar(30) |  |  | Invoice number, per business per type per financial year |
| `invoice_date` | date |  |  | Invoice date |
| `currency` | char(3) (default INR) |  |  | Invoice currency |
| `exchange_rate` | decimal(12,6) | yes |  | INR per unit of a foreign currency (commercial invoices) |
| `grand_total` | decimal(12,2) |  |  | Invoice amount |
| `export_details` | json | yes |  | Export details as JSON: incoterms, ports, country of origin, weights |
| `template_id` | bigint | yes | templates.template_id | templates.template_id it was rendered with |
| `file_path` | varchar(255) | yes |  | Stored path of the generated PDF (never a URL) |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint |  | users.user_id | users.user_id who created the row |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |
| `status` | enum: issued,cancelled (default issued) |  |  | cancelled keeps its number (GST); a correction is a credit note, never an edit |
| `financial_year` | smallint unsigned | yes |  | Start year of the client financial year the number belongs to (2026 = 2026-27); fixed at numbering, never recomputed |
| `sequence_no` | int unsigned | yes |  | Numeric part of the document number inside that financial year; next = max + 1 |

Keys: unique (business_id, invoice_type, financial_year, sequence_no) · unique (business_id, invoice_type, invoice_no) · unique (order_id, invoice_type)

#### 39. `credit_notes`
Store credit of a customer (sales return or goodwill); used up as a payment on later orders

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `credit_note_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | clients.client_id | clients.client_id |
| `business_id` | bigint |  | businesses.business_id | businesses.business_id |
| `party_id` | bigint |  | parties.party_id | parties.party_id of the customer it belongs to |
| `order_id` | bigint | yes | orders.order_id | orders.order_id it came from (the return order) |
| `source` | enum: return,manual |  |  | Why it was issued |
| `credit_note_no` | varchar(30) |  |  | Number per business per financial year, e.g. CN/2026-27/0007 |
| `credit_note_date` | date |  |  | Issue date |
| `amount` | decimal(12,2) |  |  | Credit issued |
| `used_amount` | decimal(12,2) (default 0.00) |  |  | Sum of payments made with it; balance = amount - used_amount |
| `expires_on` | date | yes |  | Last day it can be used; NULL = never expires |
| `status` | enum: open,used,expired,cancelled (default open) |  |  | open while balance > 0 |
| `template_id` | bigint | yes | templates.template_id | templates.template_id its document was rendered with |
| `remarks` | varchar(255) | yes |  | Free-text remarks |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint |  | users.user_id | users.user_id who created the row |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |
| `financial_year` | smallint unsigned | yes |  | Start year of the client financial year the number belongs to (2026 = 2026-27); fixed at numbering, never recomputed |
| `sequence_no` | int unsigned | yes |  | Numeric part of the document number inside that financial year; next = max + 1 |

Keys: index (party_id, status) · unique (business_id, credit_note_no) · unique (business_id, financial_year, sequence_no)

#### 40. `payments`
Money received from customers and paid to suppliers / referrers; several part payments per order or purchase allowed

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `payment_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | clients.client_id | clients.client_id |
| `business_id` | bigint |  | businesses.business_id | businesses.business_id |
| `party_id` | bigint | yes | parties.party_id | parties.party_id who paid or was paid |
| `payment_direction` | enum: received,paid |  |  | received = money in, paid = money out |
| `reference_type` | enum: order,purchase,commission | yes |  | What it settles; NULL = advance / on-account |
| `reference_id` | bigint | yes |  | order_id, purchase_id or commission_id it settles |
| `amount` | decimal(12,2) |  |  | Amount of this payment (can be a part payment) |
| `payment_method` | enum: cash,upi,card,bank,gateway,credit_note,other |  |  | How it was paid; gateway = payment link / payout through the client's own gateway |
| `credit_note_id` | bigint | yes | credit_notes.credit_note_id | credit_notes.credit_note_id used (payment_method credit_note) |
| `transaction_reference` | varchar(100) | yes |  | UTR / cheque / card / gateway payment id |
| `reversed_payment_id` | bigint | yes | payments.payment_id | A reversal: the payment it cancels (payments are insert-only; a mistake is a new opposite row, needs Approve on Payments) |
| `idempotency_key` | varchar(36) | yes |  | UUID sent by the app; a retried request finds the first payment instead of recording it twice |
| `payment_date` | date |  |  | Date of payment |
| `remarks` | varchar(255) | yes |  | Free-text remarks |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint |  | users.user_id | users.user_id who created the row |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |

Keys: index (business_id, party_id) · index (business_id, payment_date) · index (reference_type, reference_id) · unique (business_id, idempotency_key)

#### 41. `commissions`
Commission set by hand on an order (who + how much); internal, never printed; payable once the order is fully paid

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `commission_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | clients.client_id | clients.client_id |
| `business_id` | bigint |  | businesses.business_id | businesses.business_id |
| `party_id` | bigint |  | parties.party_id | parties.party_id the commission is paid to, chosen on the order |
| `order_id` | bigint |  | orders.order_id | orders.order_id; unique, so a retry can never pay twice |
| `commission_basis` | enum: fixed,order_amount,profit (default fixed) |  |  | How the amount was worked out on the order: fixed rupees, or a percent of the amount / profit |
| `base_amount` | decimal(12,2) | yes |  | Percent basis only: subtotal - discount (excl. tax), or that minus cost_total for profit |
| `commission_rate` | decimal(5,2) | yes |  | Percent basis only: percent applied |
| `commission_amount` | decimal(12,2) |  |  | Amount owed: as typed (fixed) or base_amount x commission_rate / 100 |
| `status` | enum: pending,payable,paid,cancelled (default pending) |  |  | pending -> payable (order fully paid) -> paid; cancelled on order cancel / return |
| `payment_id` | bigint | yes | payments.payment_id | payments.payment_id of the payout |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint |  | users.user_id | users.user_id who created the row |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |

Keys: index (business_id, party_id, status) · unique (order_id)

#### 42. `payment_links`
Payment links created on the client's own gateway (Razorpay / PhonePe); the paid webhook records a payment

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `payment_link_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | clients.client_id | clients.client_id |
| `business_id` | bigint |  | businesses.business_id | businesses.business_id |
| `party_id` | bigint | yes | parties.party_id | parties.party_id it was sent to |
| `order_id` | bigint | yes | orders.order_id | orders.order_id it collects for; NULL = on-account |
| `client_integration_id` | bigint |  | client_integrations.client_integration_id | client_integrations.client_integration_id that created it; its secret, and only its, verifies the webhook |
| `gateway` | varchar(20) |  |  | razorpay or phonepe (a client_integrations provider) |
| `gateway_link_id` | varchar(100) | yes |  | Link id returned by the gateway |
| `short_url` | varchar(255) | yes |  | Link the customer opens |
| `amount` | decimal(12,2) |  |  | Amount asked |
| `status` | enum: created,paid,expired,cancelled (default created) |  |  | created -> paid (webhook) / expired / cancelled |
| `expires_at` | datetime | yes |  | Link stops working after this |
| `payment_id` | bigint | yes | payments.payment_id | payments.payment_id recorded when paid |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint |  | users.user_id | users.user_id who created the row |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |

Keys: index (business_id, status) · unique (gateway, gateway_link_id)

#### 43. `expenses`
Client expenses, optionally tied to one business

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `expense_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | clients.client_id | clients.client_id |
| `business_id` | bigint | yes | businesses.business_id | businesses.business_id; NULL = applies to the whole client |
| `expense_type` | enum: stock,salary,business,other |  |  | stock / salary / business / other |
| `vendor_party_id` | bigint | yes | parties.party_id | parties.party_id paid to (vendor) |
| `employee_user_id` | bigint | yes | users.user_id | users.user_id of the employee, for a salary |
| `amount` | decimal(12,2) |  |  | Expense amount |
| `tax_amount` | decimal(12,2) (default 0.00) |  |  | GST on the bill |
| `expense_date` | date |  |  | Date of the expense |
| `payment_method` | enum: cash,upi,card,bank,other |  |  | How it was paid |
| `remarks` | varchar(255) | yes |  | Free-text remarks |
| `attachment_path` | varchar(255) | yes |  | Stored path of the bill photo / PDF |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint |  | users.user_id | users.user_id who created the row |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |
| `deleted_at` | datetime | yes |  | Soft delete: hidden, kept for history |

Keys: index (business_id, expense_date) · index (client_id, expense_date)

### Level 5 · Logs

#### 44. `application_logs`
Application-level audit trail: every important change, by a user or an admin

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `application_log_id` | bigint |  |  | Primary key |
| `client_id` | bigint | yes |  | clients.client_id where it happened |
| `business_id` | bigint | yes |  | businesses.business_id where it happened |
| `admin_id` | bigint | yes |  | admins.admin_id when a super admin did it (created_by is then NULL) |
| `module_name` | varchar(30) |  |  | Area changed: order, product, plan, system_config, login ... |
| `record_id` | bigint | yes |  | Primary key of the changed record |
| `action` | varchar(30) |  |  | created / updated / deleted / login / logout ... |
| `changed_values` | json | yes |  | JSON of old and new values of the changed fields |
| `ip_address` | varchar(45) | yes |  | IP address the request came from |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint | yes | users.user_id | users.user_id who created the row; NULL when created by sign-up, the system or an admin |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |

Keys: index (business_id, module_name, record_id) · index (client_id, created_at) · index (created_at) · index (module_name, record_id)

#### 45. `notifications`
Every fired notification on every channel, sent or failed; the client panel shows push only

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `notification_id` | bigint |  |  | Primary key |
| `client_id` | bigint | yes |  | clients.client_id it concerns |
| `business_id` | bigint | yes |  | businesses.business_id it concerns |
| `user_id` | bigint | yes |  | users.user_id it was sent to; NULL for an outside contact or an admin |
| `admin_id` | bigint | yes |  | admins.admin_id it was sent to (admin panel bell + push) |
| `channel` | enum: email,push,whatsapp,sms |  |  | Delivery channel |
| `event_name` | varchar(50) |  |  | Why it was sent: low_stock, order_confirmed, subscription_expiring ... |
| `recipient` | varchar(191) | yes |  | Email (lowercase) or phone; NULL for push (sent to the user's devices) |
| `title` | varchar(150) | yes |  | Title / subject |
| `body` | text |  |  | Message text |
| `payload` | json | yes |  | Data for the app: deep link, record IDs |
| `status` | enum: queued,sent,failed (default queued) |  |  | queued -> sent / failed |
| `provider` | varchar(30) | yes |  | Who delivered it: fcm, smtp, msg91, twilio, gupshup |
| `provider_message_id` | varchar(100) | yes |  | Message ID returned by the provider |
| `delivery_details` | json | yes |  | Per-device push results / provider response summary |
| `error_message` | varchar(255) | yes |  | Last failure reason |
| `attempt_count` | tinyint unsigned (default 0) |  |  | Number of send attempts |
| `sent_at` | datetime | yes |  | When it was delivered to the provider |
| `read_at` | datetime | yes |  | When the user read it (push only; the bell in the client panel) |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint | yes | users.user_id | users.user_id who created the row; NULL when created by sign-up, the system or an admin |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |

Keys: index (admin_id, read_at) · index (client_id, created_at) · index (created_at) · index (status, created_at) · index (user_id, channel, read_at)

## 5. What changes together (one `DB::transaction`)

| Action | Rows touched |
|---|---|
| Sign-up | `users` → (`email_verified_at` after the emailed link) → `clients` (one per user) |
| Open a business | `businesses` → default `warehouses` row "Main" → trial `subscriptions` (first business only, `clients.trial_used = true`) → `businesses.subscription_ends_at` |
| Subscription paid | `subscription_payments.payment_status = paid` → new `subscriptions` period starting at `max(now, ends_at)` → `businesses.subscription_ends_at` |
| Register product | `products` → one `stocks` row per warehouse (quantity 0) |
| Receive purchase | `purchases.status = received` → `purchase_items.landed_cost` → `stock_movements` (+) → `stocks.quantity` + `products.total_stock_quantity` + weighted-average `cost_price` (+ `product_batches`) |
| Confirm order | stock check (`settings.allow_negative_stock`) → `orders` (+ `party_info` with name / phone / GSTIN and the chosen billing + delivery `party_addresses` copied in, `business_info`) + `order_items` (snapshots, `unit_cost`) → `cost_total` → `stock_movements` (−) → `stocks` + `products` → `parties.balance_amount` (credit sale) → commission typed on the order (optional) → `commissions` (`pending`) + `commission_total` → credit note applied = `payments` (`credit_note`) + `credit_notes.used_amount` / `status` |
| Payment link paid (gateway webhook, idempotent on `gateway_link_id`) | `payment_links.status = paid` → `payments` (`gateway`) → same as "Take a (part) payment" → `payment_links.payment_id` |
| Take a (part) payment | `payments` → `orders/purchases.paid_amount` + `payment_status` → `parties.balance_amount`; order now `paid` → its commission becomes `payable` (referrer `balance_amount`) |
| Pay commission | `payments` (`paid`, `reference_type = commission`) → `commissions.status = paid`, `payment_id` |
| Cancel / return order | return `orders` row (`return_status` requested → approved) → received: `stock_movements` (+) at original `unit_cost` for `is_restocked` lines, write-off for the rest → commission `cancelled` / reduced (if already paid, owed back via `balance_amount`) → refunded: cash / bank `payments` (`paid`), or `credit_notes` (`source = return`), or exchange: new sale with `parent_order_id` = return, the return value applied as payment, difference collected or refunded |
| Move stock between warehouses | `stock_movements` `transfer_out` + `transfer_in` → both `stocks.quantity`; product total unchanged |
| Issue invoice | next `invoice_no` (per business per FY, locked) → `invoices` → PDF from the order snapshots → `file_path` |
| New client / subscription paid | `Client` created or `SubscriptionPayment` turns `paid` (model hooks) → one `notifications` row per active verified admin (`admin_id`, channel push) → queued job pushes to `admin_devices` via FCM, records status; invalid tokens deleted |
| Cron fires / admin runs a command | `cron_logs` row (running / queued) → output, duration, status → `cron_masters` totals (`total_runs`, success / failed, average, last run); a one-time cron switches itself off |
| Any important change | `application_logs` row (user via `created_by`, or `admin_id`) |
