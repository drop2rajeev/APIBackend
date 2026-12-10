# APIBackend — Database Architecture (MySQL 8 or PostgreSQL)

> Updated: 2026-12-10 (48 tables built: framework, `admins`, `currencies`, `countries`, `plans`, `password_reset_tokens`, `users`, `personal_access_tokens`, `clients`, `departments`, `businesses`, `business_addresses`, `warehouses`, `employees`, `subscriptions`, `categories`, `products`, `stocks`, `product_batches`, `stock_movements`, `parties`, `party_addresses`, `purchases`, `purchase_items`, `templates`, `orders`, `order_items`, `invoices`, `credit_notes`, `payments`, `commissions`, `expenses`, `client_integrations`, `payment_links`, `notifications`, `z_application_logs`, `z_client_logs`, `z_business_logs`, `z_department_logs`, `z_employee_logs`, `z_product_logs`, `z_party_logs`, `z_purchase_logs`, `z_order_logs`; default data from `ApplicationDataSeeder`; every other table is planned in section 4b).
> Section 4 is **generated from the live schema** (every column has a DB comment) — regenerate it after any schema change. Section 4b holds the planned tables.

---

## 1. Rules

Rules about tables not built yet (section 4b) are the design those tables will be built to.

| Rule | Detail |
|---|---|
| One file, hierarchy order | The **whole database** (Laravel framework, Sanctum, application) is one migration, read top to bottom: Base · Framework, then LEVEL 0 → 5; a table always comes after the tables it points to. 10 tables built now; planned tables join the same file at their level as each module is built. |
| Not created | Passport `oauth_*` (Sanctum bearer tokens only), `sessions` (no server sessions), `job_batches` (no batches), `admin_devices` (a device = a sign-in row in `personal_access_tokens`). Password resets do use `password_reset_tokens` (Laravel broker; admin rows keyed `admin:` + email). |
| API only | Every portal — admin, client, employee, later customer — talks to the API; frontends (React admin; Vue.js client + employee, in this repo) hold no data of their own. |
| Owner of each fact | Person facts (name, email, phone, birthday) only in `users` / `admins`; shop facts (name, logo, GSTIN, addresses, code) only in `businesses` and `business_addresses`; `clients` keeps account settings only (owner, currency, FY start, status, trial). |
| Names | Every table, column, variable and method name says what it holds or does, without a comment: `code_hash` (not `code`), `product_batch_id`, `system_config_id`, `cron_masters` + `cron_logs`. The only prefix is `z_` on log tables (`z_application_logs`, `z_<module>_logs`), so they sort last; no abbreviations (`quantity`, never `qty`) except well-known ones: `id`, `gstin`, `hsn_code`, `mrp`, `otp`. |
| Database | Runs on **MySQL 8 and PostgreSQL**: portable Blueprint types only, JSON columns are `jsonb()`, no MySQL-only SQL. Emails are stored lowercase and looked up lowercase; `App\Database\CaseInsensitiveQueryBuilder` (case-insensitive text compares on pgsql) comes when a case-insensitive pgsql lookup needs it. |
| Primary key | `{singular}_id`, e.g. `order_id`. |
| Foreign key names | End with the key they point to: `user_id`, `referrer_user_id`, `employee_user_id`, `customer_party_id`, `supplier_party_id`, `referred_by_party_id`, `vendor_party_id`. Only `created_by` / `updated_by` are exempt. |
| Audit columns | **Every** application table (not the framework / Sanctum ones): `created_at`, `updated_at`, `created_by`, `updated_by`. `created_by` / `updated_by` are plain columns with **no FK** (never queried, people are never hard-deleted, each FK would cost MySQL an index): Level-0 tables hold an `admins.admin_id`, all others a `users.user_id`. NOT NULL, default 1 = the System account (id 1 in `admins` and `users`, seeded first by `ApplicationDataSeeder::defaultAdminAndUser()`, never able to sign in) for sign-up, jobs, seeders and the console; the `RecordsAuthor` trait fills the signed-in admin / user. |
| Comments | Every table and every column has a DB comment explaining it; names are self-explanatory (`quantity`, `date_of_birth`, `reference_id`, `order_type` …). |
| Dates | `DATETIME`, never `TIMESTAMP` (ends 2038-01-19). Timezone: one source, `config/app.php` → `Asia/Kolkata`; the DB session follows it. |
| Money / quantity | `DECIMAL(12,2)` / `DECIMAL(12,3)`; rates `DECIMAL(5,2)`. |
| Emails | Never stored with a capital letter: lowercased on the way in (FormRequest `prepareForValidation()`, console commands, social sign-in) and looked up lowercase. No model trait and no DB CHECK yet. |
| Branding | A client shows its own `businesses.name` + `businesses.logo_path` (PNG / JPG / WebP ≤ 1 MB, re-encoded to 256 px WebP, random name, no SVG). The copyright line is always the platform company's: `APP_SETTINGS.brand` (product_name, company_name, website, support_email) set by the super admin, built by `SystemConfig::copyright()`, added by the renderer outside every editable template — no client can change or hide it. |
| Codes | `users.referral_code` (10) and `businesses.business_code` (10) come from the `UniqueCode` trait: random over `ABCDEFGHJKMNPQRSTUVWXYZ23456789`, unique incl. soft-deleted rows, generated on create, any later change throws. `users.referrer_user_id` is set once at sign-up (typed code or `?ref=` link) and never rewritten; nothing is earned for it. |
| Sign-in ID | Email only; no username, and `phone` is unique contact data, never verified or used to sign in. Emails are verified before any client / employee route works. |
| Addresses | Clients and warehouses keep their address in their own columns; a business has `business_addresses` and a customer / supplier has `party_addresses` (any number, billing / delivery flags, one default). |
| Customer lookup | `parties` unique (business_id, phone): the mobile number typed in the client top bar finds exactly one customer. `products` unique (business_id, barcode): one scan finds one product. |
| Returns / exchange / refund | A return is an order (`order_type = return`, `parent_order_id` = the sale) with `return_status` requested → approved → received → refunded / rejected and `refund_method` cash / bank (money-out `payments`), credit_note (`credit_notes`) or exchange (a new sale whose `parent_order_id` is the return uses its value). Supplier returns mirror it on `purchases`. |
| Profit | Booked profit = `subtotal − discount − cost_total − commission_total`; **realised** profit = booked × collected ÷ `grand_total`, net of refunds. Cost, purchase rates, stock value, margin, profit, commission, vendor money and expenses go to the owner, that business's partners and employees whose access has **money** on (e.g. Accounts); every other response never contains them (plan §7 "Access"). |
| Employee sign-in | Email + password like everyone; the sign-in is bound to one client (`personal_access_tokens.bound_client_id`), chosen after sign-in, so a person working for two clients never sees both in one session. `businesses.business_code` is **system-generated** on create (10 random chars, no 0/O/1/I/L), an identifier only, never typed, edited or reused. |
| Access | Owner = whole account. `employees.role` partner = owner-level for that business (not billing, partners, deleting, keys); employee = their `departments.permissions` (areas × none / view / edit / approve + `money`) plus personal `employees.permissions`. Four departments seeded per client at sign-up (Management, Accounts, Sales counter, Warehouse); the owner edits or adds. Checked by the API on every request, never by the UI alone. |
| Order audit | Every order action (created, held, resumed, line / price / discount change, confirmed, payment, link sent, return step, cancelled, commission set, invoice printed / sent) is a `z_order_logs` row (`business_id`, `order_id`, `action`, old → new values); insert-only, shown as the order timeline; commission rows only to money viewers. |
| Referral vs commission | Referral is only recorded: `parties.referred_by_party_id` (like `users.referrer_user_id`), nothing is earned automatically. Commission is set by hand on an order (who + fixed ₹ or % of amount / profit) → one `commissions` row; internal, never printed. |
| Financial year | `clients.fy_start_month` (1–12, starts on the 1st; default April). One `FinancialYear` helper turns a date into its FY (start, end, label) for numbering, reports and "This FY" filters. Changeable only while the client has no numbered document (order, invoice, credit note, purchase), so numbering can never restart or overlap mid-year; after that only the super admin can change it, effective from the next FY start. |
| Currency | `clients.currency_code` (default `INR` for every client); amounts carry no currency column of their own. |
| Templates | Tax invoice, commercial invoice, credit note, every email and every SMS / push text live in `templates`: `client_id` NULL = platform default (super admin, with preview), a client row = its customised copy. Resolve: business choice (`businesses.settings.templates`) → client copy for type + event → platform `is_default`. Never hard-coded in PHP / Blade. |
| Client credentials | A client's own SMS / email / push / gateway keys live in `client_integrations.credentials` (Laravel `encrypted` cast), masked in every response, never logged. Platform secrets stay in `.env`. Never deleted: switched off with `is_active` (payment links and history point to the row); new keys = edit the row. |
| Settings rows | `system_configs` has exactly the rows `SystemConfigSeeder` defines (APP_SETTINGS, LOGIN); the admin edits values, never adds or deletes a row — a new setting is a new section inside one of them, added in the seeder. |
| Snapshots | Orders and purchases freeze party + own-business details (incl. addresses) in `party_info` / `business_info` JSON at confirm, like V3 `client_info`; order lines freeze name / HSN / unit. Documents print from snapshots, never from live rows. |
| Delivery | `orders.delivery_method` pickup (default, `shipping_charge` 0) or delivery (needs a delivery address in `party_info`); the charge is prefilled from `businesses.settings.delivery` (`charge`, `free_above`) and editable per order. GST on it at the rate of the main item (composite supply), inside `tax_total`; it is not part of product margin (a courier bill is an expense). On a return it is refunded only if ticked. |
| Held bills | A bill parked at the counter is an `orders` row with `status = draft` (+ optional `hold_label`), no `order_no` and no stock movement; resume re-checks price and stock; confirm gives the number. |
| Document numbers | `financial_year` + `sequence_no` on orders, invoices, credit notes and purchases (unique per business; invoices per type); next = max(sequence_no) + 1 in the **client financial year** under a lock on the `businesses` row, retry once on a unique error; the display number (`INV/2026-27/0001`, a January start prints `INV/2026/0001`) is built from them. Document dates are set by the server; backdating needs Approve. |
| Idempotency | `orders.idempotency_key` and `payments.idempotency_key` (UUID from the app per bill / payment), unique per business: a retried confirm or offline sync returns the first row instead of a second bill or payment. |
| Money integrity | DB CHECKs: `payments.amount > 0`, `orders.paid_amount` between 0 and `grand_total`, `credit_notes.used_amount` between 0 and `amount`. Payments are insert-only: a reversal is a new row with `reversed_payment_id`. A return line points to the sold line (`order_items.parent_order_item_id`); returned qty ≤ sold qty. One invoice per order per type (`invoices` unique (order_id, invoice_type), `status` issued / cancelled). One subscription period per gateway payment (unique `subscription_payment_id`, `gateway_payment_id`). |
| Staff status | `employees.status` invited → active → disabled, per business (`invite_expires_at`); disabling one business never touches `users.*`. |
| Token binding | Built: `personal_access_tokens.bound_client_id` = the client this sign-in works in (NULL = not chosen yet, only setup routes); the `workplace` middleware never lets one token reach another client; switching = a new token pair. |
| Payment links | `payment_links.client_integration_id` names the gateway account; its webhook is verified with that integration's secret and matched only inside that client. |
| Soft delete | Every row a person can delete (clients, businesses, warehouses, departments, employees, plans; later products, parties, expenses …), each with a restore action. Insert-only rows are never deleted: transactions are cancelled, subscriptions and ledgers stay, logs go only through retention. A deleted product frees its SKU; a deleted user's email stays taken. |
| Model, not `DB::table()` | All queries go through Eloquent models. |

## 2. Hierarchy

Built now (10 tables):

```
BASE     cache · cache_locks · jobs · failed_jobs
LEVEL 0  admins · password_reset_tokens (resets of users and admins; admin rows keyed admin: + email)
LEVEL 1  users · personal_access_tokens (Sanctum sign-ins of users and admins: access + refresh pair sharing name, device, push token)
LEVEL 3  categories ─► products ─► stocks (per warehouse) · product_batches · stock_movements (ledger, never edited)
LEVEL 4  parties (customers, vendors, referrers) ─► party_addresses · purchases ─► purchase_items · orders ─► order_items (returns = orders) ─► invoices · credit_notes · payments (insert-only, reversals) · commissions · expenses · payment_links
LEVEL 5  notifications (─► users, admins) · z_application_logs (─► admins; super-admin writes + sign-ins)
         z_client_logs · z_business_logs · z_department_logs · z_employee_logs · z_product_logs · z_party_logs · z_purchase_logs · z_order_logs (one per client module, read by its History tab)
```

Planned (section 4b), joining the built tables above:

```
LEVEL 0  admins ─┬─ system_configs
                 ├─ cron_masters ─► cron_logs (one row per registered cron + every run, scheduled or manual)
                 └─ plans (tier + duration + price, bought per business)
LEVEL 1  users ─── owns 1 ──► clients ─► templates (client copies; client_id NULL = platform defaults)
LEVEL 2  clients ─► client_integrations (own SMS / email / push / gateway keys, encrypted)
         clients ─► businesses ─┬─ subscriptions ◄── subscription_payments (full payment only)
                                ├─ business_contracts (any number, optional)
                                ├─ business_addresses (billing / delivery)
                                ├─ warehouses
                                └─ employees ◄── users (partner, or employee in a department)
         clients ─► departments (access sets: areas × level + money)
LEVEL 3  businesses ─► categories ─► products ─► stocks (per warehouse) · product_batches · stock_movements
LEVEL 4  businesses ─► parties (customer / supplier / referrer) ─► party_addresses
                       purchases ─► purchase_items          (supplier → warehouse)
                       orders ─► order_items · invoices     (warehouse → customer, referrer)
                       credit_notes (return / manual, used as payments)
                       payments (part payments for orders / purchases / commissions; cash … gateway, credit_note)
                       commissions (0–1 per order, set by hand) · payment_links (client's gateway)
                       expenses (client-level or per business)
LEVEL 5  z_<module>_logs (one per module: z_order_logs, z_product_logs …)
```

A user can be a client owner (`clients.user_id`, one account per user) **and** an employee of any business (`employees`). Super admins are a separate table (`admins`): no public sign-up, reset or user API can ever reach an admin row; their tokens are `App\Models\Admin` rows in `personal_access_tokens`, never accepted as a user token.

## 3. Payments
- **Orders and purchases:** payment can be taken later, in full or in **any number of part payments** — each is a `payments` row (`reference_type` = order / purchase, `reference_id`); `paid_amount` and `payment_status` (unpaid → partial → paid) follow.
- **Subscriptions:** always paid in full through the gateway (`subscription_payments`), never part payments.

## 4. Table reference (generated)

Generated from the live schema in migration order; every column's purpose is its DB comment.

### Base · Framework (Laravel's own tables, no audit columns)

#### 1. `cache`
Cache store when CACHE_STORE=database (Redis in production)

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `key` | varchar(255) |  |  | Cache key |
| `value` | mediumtext |  |  | Serialised value |
| `expiration` | bigint |  |  | Unix time it expires |

Keys: primary (key) · index (expiration)

#### 2. `cache_locks`
Atomic locks of the database cache store

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `key` | varchar(255) |  |  | Lock name |
| `owner` | varchar(255) |  |  | Random owner token of the holder |
| `expiration` | bigint |  |  | Unix time the lock frees itself |

Keys: primary (key) · index (expiration)

#### 3. `jobs`
Database queue: jobs waiting for a worker

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `id` | bigint |  |  | Primary key |
| `queue` | varchar(255) |  |  | Queue name: default, notifications, long ... |
| `payload` | longtext |  |  | Serialised job |
| `attempts` | smallint unsigned |  |  | Tries so far |
| `reserved_at` | int unsigned | yes |  | Unix time a worker took it; NULL = waiting |
| `available_at` | int unsigned |  |  | Unix time it may run |
| `created_at` | int unsigned |  |  | Unix time it was queued |

Keys: index (queue)

#### 4. `failed_jobs`
Jobs that failed every try

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `id` | bigint |  |  | Primary key |
| `uuid` | varchar(255) |  |  | Job UUID |
| `connection` | text |  |  | Queue connection |
| `queue` | text |  |  | Queue name |
| `payload` | longtext |  |  | Serialised job |
| `exception` | longtext |  |  | Exception with stack trace |
| `failed_at` | datetime (default CURRENT_TIMESTAMP) |  |  | When it failed for the last time |

Keys: index (failed_at) · unique (uuid)

### Level 0 · Platform

#### 5. `admins`
Super admins of the admin panel; created only from the console (no registration)

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `admin_id` | bigint |  |  | Primary key |
| `name` | varchar(100) |  |  | Full name |
| `email` | varchar(150) |  |  | Sign-in email, always lowercase |
| `phone` | varchar(16) | yes |  | Mobile with country code, digits and an optional +; contact only, never a sign-in |
| `email_verified_at` | datetime | yes |  | When the email was verified |
| `password` | varchar(255) |  |  | Hashed password |
| `is_active` | tinyint(1) (default 1) |  |  | false = cannot sign in |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint (default 1) |  |  | admins.admin_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | admins.admin_id who last changed the row; 1 = the System account (no FK) |

Keys: unique (email) · unique (phone)

#### 6. `currencies`
Currencies a client can work in; master data, read from the cache

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `currency_id` | bigint |  |  | Primary key |
| `currency_code` | char(3) |  |  | ISO 4217 code, e.g. INR |
| `name` | varchar(50) |  |  | Currency name, e.g. Indian Rupee |
| `symbol` | varchar(5) |  |  | Symbol shown next to amounts, e.g. ₹ |
| `is_active` | tinyint(1) (default 1) |  |  | false = cannot be chosen for a new client |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint (default 1) |  |  | admins.admin_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | admins.admin_id who last changed the row; 1 = the System account (no FK) |

Keys: unique (currency_code)

#### 7. `countries`
Countries for addresses; master data, read from the cache

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `country_id` | bigint |  |  | Primary key |
| `country_code` | char(2) |  |  | ISO 3166-1 alpha-2 code, e.g. IN |
| `name` | varchar(100) |  |  | Country name, e.g. India |
| `phone_code` | varchar(5) |  |  | International dialling code, e.g. +91 |
| `is_active` | tinyint(1) (default 1) |  |  | false = cannot be chosen for a new address |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint (default 1) |  |  | admins.admin_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | admins.admin_id who last changed the row; 1 = the System account (no FK) |

Keys: unique (country_code)

#### 8. `plans`
Plans & prices, bought per business: one row = tier + duration + price (INR); exactly one row is the free trial (is_trial)

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `plan_id` | bigint |  |  | Primary key |
| `plan_name` | varchar(50) |  |  | Tier name: Base, Silver, Platinum, Free trial |
| `duration_count` | smallint unsigned |  |  | Validity: months for a paid plan (1, 3, 6, 12, 24, 48), days for the trial (7, 15, 30, 365 ...) |
| `duration_unit` | enum: day,month |  |  | Unit of duration_count: day (trial) or month (paid plans) |
| `price` | decimal(12,2) |  |  | Price in INR; 0 for the trial |
| `strike_price` | decimal(12,2) | yes |  | Crossed-out original price shown next to the price |
| `max_users` | smallint unsigned | yes |  | Staff allowed in the business; NULL = unlimited |
| `max_warehouses` | smallint unsigned | yes |  | Warehouses allowed in the business; NULL = unlimited |
| `features` | json (jsonb on pgsql) | yes |  | Any other limit / switch, e.g. {"sms_per_month": 500} |
| `is_trial` | tinyint(1) (default 0) |  |  | true = the one free-trial plan (seeded, never deleted or duplicated); its days apply to new trials only |
| `is_active` | tinyint(1) (default 1) |  |  | false = not sold; the trial row off = no free trial |
| `sort_order` | tinyint unsigned (default 0) |  |  | Display order on the pricing page |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `deleted_at` | datetime | yes |  | Soft delete by the admin: hidden from the panel and buyers, kept for the subscriptions that bought it |
| `created_by` | bigint (default 1) |  |  | admins.admin_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | admins.admin_id who last changed the row; 1 = the System account (no FK) |

Keys: index (is_active, sort_order) · unique (plan_name, duration_count, duration_unit)
#### 9. `password_reset_tokens`
Pending password-reset links (Laravel password broker), one per person; admins are keyed "admin:" + email so both share this table

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `email` | varchar(255) |  |  | User email, or "admin:" + admin email |
| `token` | varchar(255) |  |  | Hashed reset token |
| `created_at` | datetime | yes |  | When the link was sent; it expires after auth.passwords.*.expire minutes |

Keys: primary (email)

### Level 1 · People and API sign-ins

#### 10. `users`
Every person who signs in to the client / employee portals

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `user_id` | bigint |  |  | Primary key |
| `name` | varchar(100) |  |  | Full name |
| `email` | varchar(150) |  |  | Sign-in email, always lowercase |
| `phone` | varchar(16) | yes |  | Mobile with country code, digits and an optional +; contact only, never a sign-in |
| `email_verified_at` | datetime | yes |  | When the email was verified; portal routes refuse access while NULL |
| `password` | varchar(255) | yes |  | Hashed password; NULL for an account made by Google / GitHub sign-up until a password is set |
| `date_of_birth` | date | yes |  | Date of birth |
| `anniversary` | date | yes |  | Wedding anniversary |
| `gender` | enum: male,female,other | yes |  | Gender |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint (default 1) |  |  | users.user_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | users.user_id who last changed the row; 1 = the System account (no FK) |

Keys: unique (email) · unique (phone)

#### 11. `personal_access_tokens`
Sanctum API sign-ins of users and admins, one row per token, with the device and its push token; there is no devices table

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `id` | bigint |  |  | Primary key |
| `tokenable_type` | varchar(255) |  |  | Model that signed in: App\Models\User or App\Models\Admin |
| `tokenable_id` | bigint |  |  | Primary key of that user / admin |
| `name` | varchar(36) |  |  | Sign-in session id (UUID) shared by its access and refresh token |
| `token` | varchar(64) |  |  | SHA-256 hash of the token |
| `abilities` | text | yes |  | JSON list: ["admin"] / ["user"] = access token, ["admin-refresh"] / ["user-refresh"] = refresh token |
| `device_id` | varchar(191) | yes |  | Id the app gives its device, so a new sign-in on it replaces the old one |
| `device_type` | enum: android,ios,web | yes |  | Kind of device |
| `device_name` | varchar(100) | yes |  | Phone / browser name, shown in signed-in devices |
| `push_token` | varchar(255) | yes |  | FCM token of this device; push goes to the person's live sign-ins |
| `bound_client_id` | bigint | yes |  | clients.client_id this sign-in works in (owner, partner or employee); NULL = not chosen yet, only setup routes work; no FK, the table is created before clients |
| `last_used_at` | datetime | yes |  | Last request made with it |
| `expires_at` | datetime | yes |  | Token stops working after this |
| `created_at` | datetime | yes |  | When the person signed in |
| `updated_at` | datetime | yes |  | When the row last changed |

Keys: index (bound_client_id) · index (device_id) · index (expires_at) · index (name) · index (push_token) · index (tokenable_type, tokenable_id) · unique (token)

### Level 1 · Client

#### 12. `clients`
The paying account (tenant) of one owner: account settings only; names, GST and addresses live on users and businesses

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `client_id` | bigint |  |  | Primary key |
| `user_id` | bigint |  | users.user_id | users.user_id of the owner; unique, so one account per person (stops repeated free trials) |
| `currency_id` | bigint |  | currencies.currency_id | currencies.currency_id every amount of this client is in; INR today |
| `fy_start_month` | tinyint unsigned (default 4) |  |  | Month the financial year starts (1-12, on the 1st); 4 = 1 April - 31 March; locked after the first numbered document |
| `status` | enum: active,suspended (default active) |  |  | suspended = blocked by the super admin |
| `trial_used` | tinyint(1) (default 0) |  |  | true once the one free trial has been given (first business) |
| `meta` | json (jsonb on pgsql) |  |  | Snapshot data read without joins: {"currency": {currency_id, currency_code, name, symbol}}; rewritten with currency_id; room for later keys |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint (default 1) |  |  | users.user_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | users.user_id who last changed the row; 1 = the System account (no FK) |
| `deleted_at` | datetime | yes |  | Soft delete: hidden, kept for history |

Keys: unique (user_id) · FK currency_id → currencies (restrict) · FK user_id → users (restrict)

#### 13. `departments`
Access sets of a client: which areas a person works in and at what level; Management, Accounts, Sales counter, Warehouse seeded with the client's first business (`Department::createDefaultsFor`, levels from `Department::DEFAULTS`)

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `department_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | clients.client_id | clients.client_id |
| `name` | varchar(50) |  |  | Shown in the employee list, e.g. Sales counter, Warehouse, Accounts |
| `permissions` | json |  |  | {"areas": {"sales": "edit", "stock": "view", ...}, "money": false}; levels none / view / edit / approve; areas from `Department::AREAS` (sales, orders, customers, products, stock, purchases, vendors, payments, expenses, reports, staff, settings) |
| `is_system` | tinyint(1) (default 0) |  |  | One of the four seeded departments: editable, never deleted |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint (default 1) |  |  | users.user_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | users.user_id who last changed the row; 1 = the System account (no FK) |
| `deleted_at` | datetime | yes |  | Soft delete: hidden, kept for history; only a non-system department with no active employee |

Keys: unique (client_id, name) — includes deleted rows: adding a deleted name again restores that row; unique (client_id, department_id) — target of employees' tenant FK

#### 14. `templates`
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
| `created_by` | bigint (default 1) |  |  | users.user_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | users.user_id who last changed the row; 1 = the System account (no FK) |

Keys: index (template_type, event_key, client_id)

Built: platform defaults seeded from `resources/templates/*.html` (`tax_invoice`, `credit_note`, event `document`); `TemplateHandler::resolve()` picks the client's active copy, else the platform default, and `render()` fills `{{name}}`, `{{#list}}…{{/list}}`, `{{^name}}…{{/name}}` with every value HTML-escaped (never Blade). Not built yet: the super-admin editor with preview, client copies, email / SMS / push templates. FK → clients, templates (restrict).

### Level 2 · Business

#### 15. `businesses`
A client's shops; each business has its own subscription

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `business_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | clients.client_id | clients.client_id owning the business |
| `user_id` | bigint |  | users.user_id | users.user_id of the owner (same as clients.user_id), kept for direct joins |
| `name` | varchar(150) |  |  | Business / shop name |
| `business_type` | varchar(30) |  |  | Kind of business: pharmacy, general, electrical, furniture, cafe, other; drives defaults |
| `business_code` | varchar(10) |  |  | System-generated on create (UniqueCode trait), never typed, changed or reused: 10 random chars without 0/O/1/I/L; staff sign in with it |
| `logo_path` | varchar(255) | yes |  | Business logo (PNG / JPG / WebP, max 1 MB, stored as WebP under a random name); NULL = initials |
| `email` | varchar(150) | yes |  | Business email, always lowercase; prefilled from the owner's users.email, editable |
| `phone` | varchar(16) | yes |  | Business phone; prefilled from the owner's users.phone (NULL when none), editable |
| `gstin` | varchar(15) | yes |  | GST number, printed on tax invoices |
| `subscription_ends_at` | datetime | yes |  | End of the current subscription period, copied from subscriptions for a fast check; NULL = no plan yet |
| `settings` | json (jsonb on pgsql) | yes |  | Business options (invoice footer, delivery charge ...), filled by later modules |
| `is_active` | tinyint(1) (default 1) |  |  | false = business switched off |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint (default 1) |  |  | users.user_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | users.user_id who last changed the row; 1 = the System account (no FK) |
| `deleted_at` | datetime | yes |  | Soft delete: hidden, kept for history |

Keys: unique (business_code) · unique (client_id, business_id) · FK client_id → clients (restrict) · FK user_id → users (restrict)

#### 16. `business_addresses`
Billing and delivery address of a business, one row per business; delivery_* stay NULL while is_delivery_same_as_billing

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `business_address_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | businesses.client_id | clients.client_id |
| `business_id` | bigint |  | businesses.business_id | businesses.business_id |
| `billing_email` | varchar(150) | yes |  | Billing contact email, always lowercase; copied from businesses.email, editable with the address |
| `billing_phone` | varchar(16) | yes |  | Billing contact phone; copied from businesses.phone, editable with the address |
| `billing_address_line1` | varchar(191) |  |  | Billing address: building, street |
| `billing_address_line2` | varchar(191) | yes |  | Billing address: area, landmark |
| `billing_city` | varchar(100) |  |  | Billing city |
| `billing_state_code` | char(2) | yes |  | Billing GST state code: same state = CGST + SGST, other state = IGST |
| `billing_pincode` | varchar(10) | yes |  | Billing PIN code |
| `billing_country_id` | bigint |  | countries.country_id | countries.country_id of the billing address |
| `is_delivery_same_as_billing` | tinyint(1) (default 1) |  |  | true = deliveries go to the billing address and the delivery_* columns stay NULL |
| `delivery_email` | varchar(150) | yes |  | Delivery contact email, always lowercase |
| `delivery_phone` | varchar(16) | yes |  | Delivery contact phone |
| `delivery_address_line1` | varchar(191) | yes |  | Delivery address: building, street |
| `delivery_address_line2` | varchar(191) | yes |  | Delivery address: area, landmark |
| `delivery_city` | varchar(100) | yes |  | Delivery city |
| `delivery_state_code` | char(2) | yes |  | Delivery GST state code |
| `delivery_pincode` | varchar(10) | yes |  | Delivery PIN code |
| `delivery_country_id` | bigint | yes | countries.country_id | countries.country_id of the delivery address |
| `meta` | json (jsonb on pgsql) | yes |  | Names read without joins: {"billing_country_name": "India", "delivery_country_name": "India"} |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint (default 1) |  |  | users.user_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | users.user_id who last changed the row; 1 = the System account (no FK) |

Keys: unique (client_id, business_id) · FK (client_id, business_id) → businesses (restrict) · FK billing_country_id → countries (restrict) · FK delivery_country_id → countries (restrict)

#### 17. `client_integrations`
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
| `created_by` | bigint (default 1) |  |  | users.user_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | users.user_id who last changed the row; 1 = the System account (no FK) |

Keys: index (client_id, channel, is_active) · FKs → clients, businesses (restrict)

Built: payment channel, provider razorpay only (`ClientIntegration::PROVIDERS`). Owner only (Settings → Integrations). `credentials` = `encrypted:array` cast (APP_KEY): key_id, key_secret, webhook_secret; every answer gives them masked (`rzp_…1234`), a blank field keeps the saved value. Save = test call to Razorpay (`last_tested_at`, `last_test_error`); switching on needs a passing test, one active per channel; `settings.mode` = live / test from the key id. Logged in `z_client_logs` (masked key id only). The webhook URL `/webhooks/razorpay/{client_integration_id}` is shown to paste into Razorpay. Not yet: SMS / email / push providers.

#### 18. `warehouses`
Stock locations (shop counter, godowns) of a business; "Main" is created with every business

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `warehouse_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | businesses.client_id | clients.client_id |
| `business_id` | bigint |  | businesses.business_id | businesses.business_id |
| `name` | varchar(100) |  |  | Warehouse name, e.g. Main, Godown Sector 5 |
| `address_line1` | varchar(191) | yes |  | Building, street |
| `address_line2` | varchar(191) | yes |  | Area, landmark |
| `city` | varchar(100) | yes |  | City |
| `state_code` | char(2) | yes |  | GST state code |
| `pincode` | varchar(10) | yes |  | PIN code |
| `country_id` | bigint | yes | countries.country_id | countries.country_id |
| `meta` | json (jsonb on pgsql) | yes |  | Names read without joins: {"country_name": "India"} |
| `is_default` | tinyint(1) (default 0) |  |  | Default warehouse used when none is chosen |
| `is_active` | tinyint(1) (default 1) |  |  | false = warehouse switched off |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint (default 1) |  |  | users.user_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | users.user_id who last changed the row; 1 = the System account (no FK) |
| `deleted_at` | datetime | yes |  | Soft delete: hidden, kept for history (stock records keep pointing to it); never the last active one |

Keys: index (client_id, business_id, is_active) · FK (client_id, business_id) → businesses (restrict) · FK country_id → countries (restrict)

#### 19. `employees`
People who work in a business; one user can work in many businesses, with access in each

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `employee_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | clients.client_id | clients.client_id; with business_id and department_id it forms the tenant FKs, so a person only gets a department of the same client |
| `business_id` | bigint |  | businesses.business_id | businesses.business_id |
| `user_id` | bigint | yes | users.user_id | users.user_id of the partner / employee, set when the invite is accepted; NULL while invited |
| `email` | varchar(150) |  |  | Invited email, always lowercase; accepting needs a sign-in with this verified email |
| `role` | enum: partner,employee |  |  | partner = owner-level incl. money data, minus billing / partners / deleting / keys; employee = access from department_id (+ permissions). The owner (clients.owner_user_id) is never listed here |
| `department_id` | bigint | yes | departments.department_id | departments.department_id giving an employee their access; NULL for partners |
| `permissions` | json | yes |  | Personal changes on top of the department, same shape; NULL = exactly the department |
| `status` | enum: invited,active,disabled (default invited) |  |  | invited = waiting for the person to accept while signed in; disabled = no access to this business only (users.is_active untouched) |
| `invite_expires_at` | datetime | yes |  | Invited: the invite stops working after this (7 days); a resend sets it 7 days ahead again |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint (default 1) |  |  | users.user_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | users.user_id who last changed the row; 1 = the System account (no FK) |
| `deleted_at` | datetime | yes |  | Soft delete = removed from the business (tokens revoked); kept so old records still show who did what |

Keys: unique (business_id, email), unique (business_id, user_id) — both include deleted rows: inviting a removed email again restores that row; index email; index (client_id, business_id, status); index user_id; FK (client_id, business_id) → businesses, (client_id, department_id) → departments

#### 20. `subscriptions`
Subscription periods of a business (trial, purchase, renewal); insert-only

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `subscription_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | businesses.client_id | clients.client_id |
| `business_id` | bigint |  | businesses.business_id | businesses.business_id subscribed |
| `plan_id` | bigint |  | plans.plan_id | plans.plan_id bought (or the trial plan) |
| `subscription_status` | enum: trial,active,expired,cancelled |  |  | trial / active / expired / cancelled |
| `starts_at` | datetime |  |  | Period start; a renewal starts at the previous ends_at, so no paid days are lost |
| `ends_at` | datetime |  |  | Period end |
| `meta` | json (jsonb on pgsql) |  |  | Plan as bought, kept if the plan changes later: {"plan": {plan_name, duration_count, duration_unit, price, strike_price, max_users, max_warehouses, features}} |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint (default 1) |  |  | users.user_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | users.user_id who last changed the row; 1 = the System account (no FK) |

Keys: index (client_id, business_id, ends_at) · FK (client_id, business_id) → businesses (restrict) · FK plan_id → plans (restrict)

### Level 3 · Catalogue & stock

#### 21. `categories`
Product categories of a business

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `category_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | clients.client_id | clients.client_id |
| `business_id` | bigint |  | businesses.business_id | businesses.business_id |
| `name` | varchar(100) |  |  | Category name, unique within the business |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint (default 1) |  |  | users.user_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | users.user_id who last changed the row; 1 = the System account (no FK) |

Keys: unique (business_id, name) · FK (client_id, business_id) → businesses (restrict)

Hard-deleted (master list, no history); once `products` is built, a category still holding products cannot be deleted ("Move its products first").

#### 22. `products`
Product catalogue of a business

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `product_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | clients.client_id | clients.client_id |
| `business_id` | bigint |  | businesses.business_id | businesses.business_id |
| `category_id` | bigint | yes | categories.category_id | categories.category_id; NULL = uncategorised (a deleted product lets go of it) |
| `name` | varchar(150) |  |  | Product name |
| `sku` | varchar(50) | yes |  | The business's own product code, unique within the business; cleared on delete so it can be reused |
| `barcode` | varchar(50) | yes |  | Barcode scanned at billing / receiving: the maker's EAN / UPC, or one generated here (EAN-13 starting 2, from product_id); cleared on delete so it can be reused |
| `hsn_code` | varchar(10) | yes |  | GST HSN code printed on invoices |
| `unit` | varchar(10) |  |  | Unit of measure: pcs, kg, ltr, strip, box ... |
| `cost_price` | decimal(12,2) (default 0.00) |  |  | Real cost: weighted average of the cost of stock received (opening stock, purchase receipts) |
| `sale_price` | decimal(12,2) (default 0.00) |  |  | Selling price |
| `mrp` | decimal(12,2) | yes |  | Maximum retail price |
| `tax_rate` | decimal(5,2) (default 0.00) |  |  | GST percent (0, 0.25, 3, 5, 12, 18, 28, 40) |
| `total_stock_quantity` | decimal(12,3) (default 0.000) |  |  | Stock across all warehouses (sum of stocks.quantity), kept in sync in the same transaction |
| `track_batch` | tinyint(1) (default 0) |  |  | true = batch number and expiry tracked (medicines) |
| `is_active` | tinyint(1) (default 1) |  |  | false = hidden from billing |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint (default 1) |  |  | users.user_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | users.user_id who last changed the row; 1 = the System account (no FK) |
| `deleted_at` | datetime | yes |  | Soft delete: hidden, kept for history |

Keys: index (business_id, name) · unique (business_id, barcode) · unique (business_id, sku) · FK (client_id, business_id) → businesses · FK category_id → categories (restrict)

Prices include GST; margin = (price without GST − cost) ÷ price without GST. `cost_price` and `total_stock_quantity` change only through `StockService::addMovement()`, under a lock on the product row. Deleting needs no stock left.

#### 23. `stocks`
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
| `created_by` | bigint (default 1) |  |  | users.user_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | users.user_id who last changed the row; 1 = the System account (no FK) |

Keys: index (business_id, is_low_stock) · unique (warehouse_id, product_id) · FKs → businesses, warehouses, products (restrict)

`is_low_stock` is a stored generated column (`quantity <= low_stock_quantity`), so the low-stock list is one indexed read.

#### 24. `product_batches`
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
| `created_by` | bigint (default 1) |  |  | users.user_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | users.user_id who last changed the row; 1 = the System account (no FK) |

Keys: index (business_id, expiry_date) · unique (product_id, warehouse_id, batch_number) · FKs → businesses, warehouses, products (restrict)

Stock coming into an existing batch averages its `unit_cost`; a movement out names the batch and is costed at it.

#### 25. `stock_movements`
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
| `created_by` | bigint (default 1) |  |  | users.user_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | users.user_id who last changed the row; 1 = the System account (no FK) |

Keys: index (business_id, product_id, created_at) · index (business_id, created_at) · FKs → businesses, warehouses, products, product_batches (restrict)

Opening stock is entered once per product and warehouse; an adjustment needs Stock = Approve and saves its reason at the start of `remarks` ("Damaged: box torn").

### Level 4 · Trade

#### 26. `parties`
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
| `phone` | varchar(20) | yes |  | Phone, unique within the business; cleared on delete so it can be reused |
| `email` | varchar(150) | yes |  | Email, always lowercase |
| `gstin` | varchar(15) | yes |  | GST number of the party |
| `balance_amount` | decimal(12,2) (default 0.00) |  |  | Running dues (khata): + party owes the business, - business owes the party |
| `referred_by_party_id` | bigint | yes | parties.party_id | parties.party_id who referred this customer; recorded only (like users.referrer_user_id), earns nothing automatically |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint (default 1) |  |  | users.user_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | users.user_id who last changed the row; 1 = the System account (no FK) |
| `deleted_at` | datetime | yes |  | Soft delete: hidden, kept for history |

Keys: index (business_id, name) · unique (business_id, phone) · FK (client_id, business_id) → businesses · FK referred_by_party_id → parties (restrict)

Two pages over one table: Customers (is_customer or is_referrer, area `customers`) and Vendors (is_supplier, area `vendors`); a party on both shows on both. A vendor's balance is money data; a customer's dues are shown to everyone with the area. Deleting needs Approve and a zero balance.

#### 27. `party_addresses`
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
| `created_by` | bigint (default 1) |  |  | users.user_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | users.user_id who last changed the row; 1 = the System account (no FK) |

Keys: index (party_id, is_default) · FK (client_id, business_id) → businesses · FK party_id → parties (restrict)

A party's first address is always the default; choosing another default clears the old one in the same transaction, and deleting the default hands it to the oldest address left. No country picker yet: `country_code` stays IN.

#### 28. `purchases`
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
| `purchase_no` | varchar(30) | yes |  | Purchase number, per business per financial year; given on receive, so a cancelled draft never uses one up |
| `supplier_invoice_no` | varchar(50) | yes |  | The supplier's own bill number |
| `purchase_date` | date |  |  | Purchase date |
| `status` | enum: draft,ordered,received,cancelled (default draft) |  |  | draft -> ordered -> received (stock comes in) / cancelled |
| `return_status` | enum: requested,sent,refunded,rejected | yes |  | Returns only: requested -> sent (stock out) -> refunded (money or vendor credit back) / rejected |
| `refund_method` | enum: cash,bank,vendor_credit | yes |  | Returns only: how the supplier pays back; vendor_credit = lowers what the business owes (parties.balance_amount) |
| `party_info` | json | yes |  | Supplier details frozen when received (name, phone, gstin, address) |
| `business_info` | json | yes |  | Own business details frozen when received (name, gstin, address) |
| `subtotal` | decimal(12,2) (default 0.00) |  |  | Sum of line totals before discount and tax |
| `discount_amount` | decimal(12,2) (default 0.00) |  |  | Discount on the whole purchase; spread into each line's landed cost |
| `other_charges_amount` | decimal(12,2) (default 0.00) |  |  | Freight, loading etc.; spread into each line's landed cost |
| `tax_total` | decimal(12,2) (default 0.00) |  |  | Total GST |
| `grand_total` | decimal(12,2) (default 0.00) |  |  | Amount payable to the supplier |
| `paid_amount` | decimal(12,2) (default 0.00) |  |  | Paid so far (sum of payments) |
| `payment_status` | enum: unpaid,partial,paid (default unpaid) |  |  | unpaid / partial / paid |
| `remarks` | varchar(255) | yes |  | Free-text remarks |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint (default 1) |  |  | users.user_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | users.user_id who last changed the row; 1 = the System account (no FK) |
| `financial_year` | smallint unsigned | yes |  | Start year of the client financial year the number belongs to (2026 = 2026-27); fixed at numbering, never recomputed |
| `sequence_no` | int unsigned | yes |  | Numeric part of the document number inside that financial year; next = max + 1 |

Keys: index (business_id, purchase_date) · index (business_id, supplier_party_id) · index (business_id, status) · unique (business_id, financial_year, sequence_no) · unique (business_id, purchase_no) · FKs → businesses, parties, warehouses, purchases (restrict)

Built flow: draft (anyone with Purchases = Edit; rates and charges only read from people with money access, kept from the draft otherwise) → received (money access needed: number `PUR/2026-27/0001` from `NumbersDocuments`, party / business snapshots, every line into stock through `StockService::addMovement()` at landed cost, `parties.balance_amount` lowered by `grand_total`) or cancelled (drafts only). Another date than today needs Approve on Purchases. Not built yet: `ordered`, returns, payments (`paid_amount` stays 0).

#### 29. `purchase_items`
Lines of a purchase

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `purchase_item_id` | bigint |  |  | Primary key |
| `purchase_id` | bigint |  | purchases.purchase_id | purchases.purchase_id |
| `product_id` | bigint |  | products.product_id | products.product_id |
| `batch_number` | varchar(50) | yes |  | Batch number, for batch-tracked products |
| `expiry_date` | date | yes |  | Batch expiry date |
| `quantity` | decimal(12,3) |  |  | Quantity bought |
| `unit_price` | decimal(12,2) |  |  | Price per unit from the supplier, before GST |
| `tax_rate` | decimal(5,2) (default 0.00) |  |  | GST percent |
| `tax_amount` | decimal(12,2) (default 0.00) |  |  | GST on this line |
| `line_total` | decimal(12,2) |  |  | quantity x unit_price |
| `landed_cost` | decimal(12,2) (default 0.00) |  |  | Real cost of one unit incl. its share of other charges less discount; feeds products.cost_price |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint (default 1) |  |  | users.user_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | users.user_id who last changed the row; 1 = the System account (no FK) |

Keys: index (purchase_id) · FKs → purchases, products (restrict)

Landed unit cost = (line total + (other charges − discount) × line total ÷ subtotal) ÷ quantity, fixed on receive; GST is not part of the cost (input credit).

#### 30. `orders`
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
| `refund_method` | enum: cash,bank,credit_note,account,exchange | yes |  | Returns only: cash / bank = money-out payments, credit_note = credit_notes row, account = kept on the customer balance (lowers what they owe), exchange = value used on a new sale (parent_order_id) |
| `return_reason` | varchar(100) | yes |  | Returns only: damaged, wrong item, not needed, expired ... |
| `payment_status` | enum: unpaid,partial,paid (default unpaid) |  |  | unpaid / partial / paid; paid makes the commission payable |
| `party_info` | json | yes |  | Customer details frozen at confirm (name, phone, gstin, billing + delivery address); NULL = walk-in. A held bill with delivery keeps only `delivery_address_id` here until confirm |
| `business_info` | json | yes |  | Own business details frozen at confirm; invoices print from these, never from live rows |
| `delivery_method` | enum: pickup,delivery (default pickup) |  |  | pickup = customer takes it (no charge); delivery = the business delivers to the delivery address in party_info |
| `subtotal` | decimal(12,2) (default 0.00) |  |  | Sum of line quantity x unit price before discounts, without GST |
| `discount_amount` | decimal(12,2) (default 0.00) |  |  | All discounts of the order (line + bill), without GST; the bill discount is spread over the lines |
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
| `created_by` | bigint (default 1) |  |  | users.user_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | users.user_id who last changed the row; 1 = the System account (no FK) |
| `financial_year` | smallint unsigned | yes |  | Start year of the client financial year the number belongs to (2026 = 2026-27); fixed at numbering, never recomputed |
| `sequence_no` | int unsigned | yes |  | Numeric part of the document number inside that financial year; next = max + 1 |
| `idempotency_key` | varchar(36) | yes |  | UUID sent by the app per bill; a retried confirm (network drop, offline sync) finds the first order instead of creating a second |

Keys: index (business_id, created_by) · index (business_id, customer_party_id) · index (business_id, order_date) · index (business_id, status) · index (client_id, order_date) · unique (business_id, financial_year, sequence_no) · unique (business_id, idempotency_key) · unique (business_id, order_no) · FKs → businesses, parties, warehouses, orders (restrict)

Built flow: counter prices include GST; each line's taxable value = what is paid for it × 100 ÷ (100 + rate), GST = the rest; GST on delivery at the rate of the biggest line; the bill is rounded to the rupee. Held bill = draft (Sales = Edit, no stock reserved, no number) → confirmed in the same request (`confirm: true`) or later by PUT: stock out through `StockService::addMovement()` (batch products: the chosen batch or the one expiring first), number `ORD/2026-27/0001`, snapshots, `parties.balance_amount` + grand_total, the money taken now as `payments` rows; a walk-in pays the whole bill. Cancel: a held bill needs Approve on Sales; a confirmed one Approve on Orders and no money taken (stock back at its sale cost, balance back, number stays used). Returns (built): an order row with `order_type` return and `parent_order_id`; lines copy the sold line (name, HSN, unit, batch, unit cost) with `parent_order_item_id`, priced pro rata from its net price; returned qty ≤ sold − earlier returns that are not rejected. requested (Orders = Edit) → approved / rejected (Approve on Orders) → received (`status` confirmed; restocked lines back through `addMovement('sale_return')` at the sale cost, written-off lines stay out; customer balance − value) → refunded: cash / bank = money-out payment on the return (never more than was paid on the sale less earlier refunds), credit_note = `credit_notes` row, account = stays on the balance; a walk-in only cash / bank. Returns have no number of their own (the credit note carries one); their timeline rows go on the sale's `z_order_logs`; a sale with returns cannot be cancelled. Delivery charge is not refunded. Not built yet: exchange in one step, commission, invoices, delivery default from business settings, a discount limit.

#### 31. `order_items`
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
| `unit_price` | decimal(12,2) |  |  | Selling price per unit without GST (worked out from the GST-inclusive price) |
| `discount_amount` | decimal(12,2) (default 0.00) |  |  | Discount on this line incl. its share of the bill discount, without GST |
| `tax_rate` | decimal(5,2) (default 0.00) |  |  | GST percent |
| `tax_amount` | decimal(12,2) (default 0.00) |  |  | GST on this line |
| `line_total` | decimal(12,2) |  |  | quantity x unit_price - discount_amount (taxable value) |
| `unit_cost` | decimal(12,2) (default 0.00) |  |  | Cost of one unit at the moment of sale (from the stock ledger row), for margin |
| `parent_order_item_id` | bigint | yes | order_items.order_item_id | Return lines: the sold line returned; total returned qty never exceeds it, refund priced from its net price |
| `is_restocked` | tinyint(1) (default 1) |  |  | Return lines: false = damaged / expired, written off instead of going back to stock |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint (default 1) |  |  | users.user_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | users.user_id who last changed the row; 1 = the System account (no FK) |

Keys: index (order_id) · FKs → orders, products, product_batches, order_items (restrict)

#### 32. `invoices`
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
| `created_by` | bigint (default 1) |  |  | users.user_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | users.user_id who last changed the row; 1 = the System account (no FK) |
| `status` | enum: issued,cancelled (default issued) |  |  | cancelled keeps its number (GST); a correction is a credit note, never an edit |
| `financial_year` | smallint unsigned | yes |  | Start year of the client financial year the number belongs to (2026 = 2026-27); fixed at numbering, never recomputed |
| `sequence_no` | int unsigned | yes |  | Numeric part of the document number inside that financial year; next = max + 1 |

Keys: unique (business_id, invoice_type, financial_year, sequence_no) (named `invoices_business_type_year_sequence_unique`) · unique (business_id, invoice_type, invoice_no) · unique (order_id, invoice_type) · FKs → businesses, orders, templates (restrict)

Built: the tax invoice is issued in the confirm transaction (`INV/2026-27/0001`, its own series), marked cancelled with its order (number kept). The page is rendered on request from the order snapshot through the template: CGST + SGST when the place of supply (delivery state, else billing state, else the business's) is the business's state, IGST otherwise; HSN summary; amount in Indian words; the copyright line (`config('app.copyright')`) is added outside the template. Returned as HTML inside JSON and printed by the browser (Save as PDF); `file_path` stays empty until stored PDFs are needed. Not built yet: commercial (export) invoices, e-invoice IRN / QR, sending by email / WhatsApp.

#### 33. `credit_notes`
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
| `status` | enum: open,used,expired,cancelled (default open) |  |  | open while balance > 0; expiry is checked by date (an open note past `expires_on` answers as expired) |
| `remarks` | varchar(255) | yes |  | Free-text remarks |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint (default 1) |  |  | users.user_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | users.user_id who last changed the row; 1 = the System account (no FK) |
| `financial_year` | smallint unsigned | yes |  | Start year of the client financial year the number belongs to (2026 = 2026-27); fixed at numbering, never recomputed |
| `sequence_no` | int unsigned | yes |  | Numeric part of the document number inside that financial year; next = max + 1 |

Keys: index (party_id, status) · unique (business_id, credit_note_no) · unique (business_id, financial_year, sequence_no) · FKs → businesses, parties, orders (restrict)

Built: issued by a return refunded as `credit_note` (the credit moves from the customer's balance into the note: balance + amount) or by hand (Approve on Orders, logged in `z_party_logs`); spent at the counter as a `payments` row (`payment_method` credit_note, `credit_note_id`) — the note is locked, must belong to the order's customer and have enough left; reversing that payment puts the amount back. `template_id` joins with printing (templates table).

#### 34. `payments`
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
| `credit_note_id` | bigint | yes | credit_notes.credit_note_id | credit_notes.credit_note_id used (payment_method credit_note); FK added with the credit_notes table |
| `transaction_reference` | varchar(100) | yes |  | UTR / cheque / card / gateway payment id |
| `reversed_payment_id` | bigint | yes | payments.payment_id | A reversal: the payment it cancels (payments are insert-only; a mistake is a new opposite row, needs Approve on Payments) |
| `idempotency_key` | varchar(36) | yes |  | UUID sent by the app; a retried request finds the first payment instead of recording it twice |
| `payment_date` | date |  |  | Date of payment |
| `remarks` | varchar(255) | yes |  | Free-text remarks |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint (default 1) |  |  | users.user_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | users.user_id who last changed the row; 1 = the System account (no FK) |

Keys: index (business_id, party_id) · index (business_id, payment_date) · index (reference_type, reference_id) · unique (business_id, idempotency_key) · unique (reversed_payment_id) · FKs → businesses, parties, payments (restrict)

Built: against a received purchase (row locked, amount ≤ due, `paid_amount` / `payment_status` recomputed from its payments) or on account; every payment moves `parties.balance_amount` (received −, paid +). Money out needs money access; another date and reversals need Approve on Payments; a reversal is the opposite direction with `reversed_payment_id`, once per payment. The Idempotency-Key header (or body field) returns the first payment on a retry. Orders and commissions join `reference_type` when built.

#### 35. `commissions`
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
| `commission_amount` | decimal(12,2) |  |  | Amount owed: as typed (fixed) or base_amount x commission_rate / 100; lowered pro rata by returns |
| `status` | enum: pending,payable,paid,cancelled (default pending) |  |  | pending -> payable (order fully paid) -> paid; cancelled on order cancel / return |
| `payment_id` | bigint | yes | payments.payment_id | payments.payment_id of the payout |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint (default 1) |  |  | users.user_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | users.user_id who last changed the row; 1 = the System account (no FK) |

Keys: index (business_id, party_id, status) · unique (order_id) · FKs → businesses, parties, orders, payments (restrict)

Built: set / changed / removed on a confirmed sale by the owner or a partner (`PUT` / `DELETE /orders/{id}/commission`), mirrored in `orders.commission_total`. `PaymentService::syncCommission()` runs on every order payment: fully paid → payable (`parties.balance_amount` − amount: the business owes the party), no longer fully paid → pending (balance back). A received return lowers an unpaid commission by the share of the sale that came back (all back = cancelled); a cancelled order cancels it. Payout: money viewers with Payments = Edit pick payable rows → one money-out `payments` row each (`reference_type` commission) → paid; reversing the payout makes it payable again. Every action is on the order timeline. A paid commission never changes. Money viewers only: absent from responses otherwise.

#### 36. `payment_links`
Payment links created on the client's own gateway (Razorpay); the paid webhook records a payment

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `payment_link_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | clients.client_id | clients.client_id |
| `business_id` | bigint |  | businesses.business_id | businesses.business_id |
| `party_id` | bigint |  | parties.party_id | parties.party_id it was sent to |
| `order_id` | bigint | yes | orders.order_id | orders.order_id it collects for; NULL = on-account |
| `client_integration_id` | bigint |  | client_integrations.client_integration_id | client_integrations.client_integration_id that created it; its secret, and only its, verifies the webhook |
| `gateway` | varchar(20) |  |  | razorpay (a client_integrations provider) |
| `gateway_link_id` | varchar(100) | yes |  | Link id returned by the gateway |
| `short_url` | varchar(255) | yes |  | Link the customer opens |
| `amount` | decimal(12,2) |  |  | Amount asked |
| `status` | enum: created,paid,expired,cancelled (default created) |  |  | created -> paid (webhook) / expired / cancelled |
| `expires_at` | datetime | yes |  | Link stops working after this |
| `payment_id` | bigint | yes | payments.payment_id | payments.payment_id recorded when paid |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint (default 1) |  |  | users.user_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | users.user_id who last changed the row; 1 = the System account (no FK) |

Keys: index (business_id, status) · index (business_id, order_id) · unique (gateway, gateway_link_id) · FKs → businesses, parties, orders, client_integrations, payments (restrict)

Built: from an order's due (or part of it) or on account, to a customer with a phone or email; Razorpay sends the SMS / email (`notify`), the app copies the link for WhatsApp; an open link for the same order + amount is returned instead of a second one; expiry 1–30 days (default 7), shown as expired once past even before the event. Webhook `payment_link.paid / expired / cancelled`: HMAC-SHA256 of the raw body with that integration's own webhook secret; the link row is locked, a paid link is never paid twice, `amount_paid` must equal the row's amount; the payment (`payment_method` gateway, idempotency key `link:{id}`) goes on the order while it still owes that much, else on account. Payments = Edit sends / cancels; order timeline rows `link_created / link_paid / link_cancelled`. Not yet: PhonePe, sending through the client's own SMS / WhatsApp, links without an order picked from the Payments page.

#### 37. `expenses`
Client expenses, optionally tied to one business

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `expense_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | clients.client_id | clients.client_id |
| `business_id` | bigint | yes | businesses.business_id | businesses.business_id; NULL = applies to the whole client |
| `expense_type` | enum: stock,salary,business,other |  |  | stock / salary / business / other |
| `expense_category` | varchar(50) | yes |  | What it was for (Rent, Electricity, Freight ...); typed, earlier ones offered again |
| `vendor_party_id` | bigint | yes | parties.party_id | parties.party_id paid to (vendor) |
| `employee_user_id` | bigint | yes | users.user_id | users.user_id of the employee, for a salary |
| `amount` | decimal(12,2) |  |  | Expense amount, GST included |
| `tax_amount` | decimal(12,2) (default 0.00) |  |  | GST on the bill (part of amount) |
| `expense_date` | date |  |  | Date of the expense |
| `payment_method` | enum: cash,upi,card,bank,other |  |  | How it was paid |
| `remarks` | varchar(255) | yes |  | Free-text remarks |
| `attachment_path` | varchar(255) | yes |  | Stored path of the bill photo / PDF on the private disk (never a URL) |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint (default 1) |  |  | users.user_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | users.user_id who last changed the row; 1 = the System account (no FK) |
| `deleted_at` | datetime | yes |  | Soft delete: hidden, kept for history |

Keys: index (business_id, expense_date) · index (client_id, expense_date) · FKs → clients, businesses, parties, users (restrict)

Built: per business (`business_id` always set for now; client-wide rows wait for the P&L report). Expenses access + money on every endpoint (owner, partners, Accounts). Bill: a photo is re-encoded to WebP (1600 px), a PDF kept only if it starts with `%PDF-`; random name on the private `local` disk, streamed by `GET /expenses/{id}/bill` (never a public URL). List: period / type / category filters, totals + GST + per-category totals in one grouped query. Salary needs the employee (someone working in the business); the vendor must be the business's supplier. Changes logged in `z_expense_logs`; delete = soft delete (Expenses = Approve).

### Level 5 · Logs

#### 38. `notifications`
Every notification on every channel: queued -> sent / failed; push rows are also the bell feed

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `notification_id` | bigint |  |  | Primary key |
| `user_id` | bigint | yes | users.user_id | users.user_id it was sent to; NULL for an outside contact or an admin |
| `admin_id` | bigint | yes | admins.admin_id | admins.admin_id it was sent to |
| `channel` | enum: email,sms,whatsapp,push |  |  | Delivery channel |
| `event_name` | varchar(50) |  |  | Why it was sent: admin_login_otp, low_stock ... |
| `recipient` | varchar(191) | yes |  | Email (lowercase) or phone; NULL for push (sent to the person's devices) |
| `title` | varchar(150) | yes |  | Title / subject |
| `body` | text |  |  | Message text; a secret (OTP) is masked |
| `payload` | json (jsonb on pgsql) | yes |  | Data for the app: deep link, record ids |
| `status` | enum: queued,sent,failed (default queued) |  |  | queued -> sent / failed |
| `provider` | varchar(30) | yes |  | Who delivered it: smtp, fcm, twilio, log |
| `provider_message_id` | varchar(100) | yes |  | Message id returned by the provider |
| `delivery_details` | json (jsonb on pgsql) | yes |  | Per-device push results / provider response summary |
| `error_message` | varchar(255) | yes |  | Last failure reason |
| `attempt_count` | tinyint unsigned (default 0) |  |  | Send attempts so far |
| `sent_at` | datetime | yes |  | When the provider accepted it |
| `read_at` | datetime | yes |  | When the person read it (push / bell only) |
| `created_at` | datetime | yes |  | When it was fired |
| `updated_at` | datetime | yes |  | When the row last changed |
| `created_by` | bigint (default 1) |  |  | users.user_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | users.user_id who last changed the row; 1 = the System account (no FK) |

Keys: index (admin_id, read_at) · index (created_at) · index (user_id, channel, read_at) · FK user_id → users, admin_id → admins (restrict; each reuses the bell index it leads)

#### 39. `z_application_logs`
Audit trail, insert-only: every super-admin write and sign-in attempt; rows older than services.audit_log.retention_days are deleted daily

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `application_log_id` | bigint |  |  | Primary key; the list pages by it, newest first |
| `admin_id` | bigint | yes | admins.admin_id | admins.admin_id who did it; NULL for a sign-in attempt with an email no admin has |
| `module_name` | varchar(30) |  |  | Area: sign_in ... (ApplicationLog::ADMIN_MODULES) |
| `action` | varchar(30) |  |  | What happened: signed_in, failed, signed_out ... |
| `record_id` | bigint | yes |  | Primary key of the record it is about |
| `changed_values` | json (jsonb on pgsql) | yes |  | Old -> new values of changed fields, or the sign-in details (email typed, method, reason); never a password or token |
| `ip_address` | varchar(45) | yes |  | IP address the request came from |
| `created_at` | datetime | yes |  | When it happened |
| `updated_at` | datetime | yes |  | Same as created_at: rows are never changed |
| `created_by` | bigint (default 1) |  |  | admins.admin_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | admins.admin_id who last changed the row; 1 = the System account (no FK) |

Keys: index (created_at) · index `z_application_logs_module_action_index` (module_name, action, application_log_id) · index `z_application_logs_module_record_index` (module_name, record_id, application_log_id) · index (admin_id, application_log_id) · FK admin_id → admins (restrict; reuses the admin index)

#### 40–48. `z_client_logs` · `z_business_logs` · `z_department_logs` · `z_employee_logs` · `z_product_logs` · `z_party_logs` · `z_purchase_logs` · `z_order_logs` · `z_expense_logs`
One insert-only log table per client module, all built by the migration's `$moduleLog` closure with the same columns; read only by that module's History tab (owner + partners, `workplace:partner`); written through `ModuleLog::record()`; rows older than services.audit_log.retention_days are deleted daily.

| Table | Keys (each an FK, restrict) | Written by |
|---|---|---|
| `z_client_logs` | `client_id` → clients | Company settings changed |
| `z_business_logs` | `business_id` → businesses | Business added, profile / address / logo changed, free trial started (owner-only row) |
| `z_department_logs` | `client_id` → clients, `department_id` → departments | Department added, changed, deleted, restored |
| `z_employee_logs` | `business_id` → businesses, `employee_id` → employees | Invited, invite sent again, access changed, disabled, enabled, removed, restored |
| `z_product_logs` | `business_id` → businesses, `product_id` → products | Product added, changed (price, GST, codes …), barcode generated, deleted; stock changes live in `stock_movements` instead |
| `z_party_logs` | `business_id` → businesses, `party_id` → parties | Customer / vendor / referrer added, details changed, address added / changed / deleted, deleted; balances move with orders, purchases and payments instead |
| `z_purchase_logs` | `business_id` → businesses, `purchase_id` → purchases | Draft saved / changed, received into stock, cancelled |
| `z_order_logs` | `business_id` → businesses, `order_id` → orders | The order timeline: bill held, changed, confirmed, cancelled |

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `<module>_log_id` | bigint |  |  | Primary key; the History tab pages by it, newest first |
| keys above | bigint |  | see above | The record the change belongs to |
| `action` | varchar(30) |  |  | What happened (ModuleLog::MODULES actions) |
| `changed_values` | json (jsonb on pgsql) | yes |  | Old -> new values of changed fields, or the details of the action; never a password or token |
| `ip_address` | varchar(45) | yes |  | IP address the request came from |
| `created_at` | datetime | yes |  | When it happened |
| `updated_at` | datetime | yes |  | Same as created_at: rows are never changed |
| `created_by` | bigint (default 1) |  |  | users.user_id who made the change; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | users.user_id who last changed the row; 1 = the System account (no FK) |

Keys: index (key, `<module>_log_id`) for every key · index (created_at)

## 4b. Planned tables (not built yet)

The design each table will be built to, joining the single migration at its level when its module is built. Planned columns on built tables:

- `users`: `referral_code` (unique, `UniqueCode`), `referrer_user_id` (→ users), `is_active`, `deleted_at`.
- `notifications`: `client_id`, `business_id`, with index (client_id, created_at) · index (status, created_at).

### Level 0 · Platform

#### 1. `system_configs`
Application settings, one row per group (APP_SETTINGS, LOGIN); rows come only from SystemConfigSeeder, the admin edits values, never adds or deletes; cached in Redis; never secrets

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `system_config_id` | bigint |  |  | Primary key |
| `config_key` | varchar(100) |  |  | Setting name, e.g. APP_SETTINGS, LOGIN, SUBSCRIPTION |
| `config_value` | json |  |  | Setting value as JSON |
| `description` | varchar(255) | yes |  | What the setting controls, shown to the admin |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint (default 1) |  |  | admins.admin_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | admins.admin_id who last changed the row; 1 = the System account (no FK) |

Keys: unique (config_key)

#### 2. `cron_masters`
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
| `created_by` | bigint (default 1) |  |  | admins.admin_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | admins.admin_id who last changed the row; 1 = the System account (no FK) |
| `deleted_at` | datetime | yes |  | Soft delete: removed from the registry, history kept |

Keys: index (is_active)

#### 3. `cron_logs`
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
| `created_by` | bigint (default 1) |  |  | admins.admin_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | admins.admin_id who last changed the row; 1 = the System account (no FK) |

Keys: index (created_at) · index (cron_master_id, cron_log_id) · index (status, created_at)

### Level 1 · Client

#### 4. `templates`
Built: see section 4.

### Level 2 · Business

#### 5. `client_integrations`
Built: see section 4.

#### 6. `subscription_payments`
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
| `created_by` | bigint (default 1) |  |  | users.user_id who created the row; 1 = the System account (no FK) |
| `updated_by` | bigint (default 1) |  |  | users.user_id who last changed the row; 1 = the System account (no FK) |

Keys: unique (gateway, gateway_order_id) · unique (gateway_payment_id)

#### 7. `business_contracts`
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
| `updated_by` | bigint (default 1) |  |  | users.user_id who last changed the row; 1 = the System account (no FK) |

### Level 3 · Catalogue & stock

#### 8. `categories`
Built: section 4, table 19.

#### 9. `products`
Built: see section 4.

#### 10. `stocks`
Built: see section 4.

#### 11. `product_batches`
Built: see section 4.

#### 12. `stock_movements`
Built: see section 4.

### Level 4 · Trade

#### 13. `parties`
Built: see section 4.

#### 14. `party_addresses`
Built: see section 4.

#### 15. `purchases`
Built: see section 4.

#### 16. `purchase_items`
Built: see section 4.

#### 17. `orders`
Built: see section 4.

#### 18. `order_items`
Built: see section 4.

#### 19. `invoices`
Built: see section 4.

#### 20. `credit_notes`
Built: see section 4.

#### 21. `payments`
Built: see section 4.

#### 22. `commissions`
Built: see section 4.

#### 23. `payment_links`
Built: see section 4.

#### 24. `expenses`
Built: see section 4.

### Level 5 · Logs

#### 25. `z_order_logs` (and one `z_<module>_logs` per later module)
The order timeline: same columns as the built module logs (section 4, tables 40–48) with keys `business_id` → businesses and `order_id` → orders; written in the same `DB::transaction` as the order change; kept at least 8 years (GST record rule) even when other logs are trimmed.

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
| New client / subscription paid | `Client` created or `SubscriptionPayment` turns `paid` (model hooks) → one `notifications` row per active verified admin (`admin_id`, channel push) → queued job pushes to that admin's `personal_access_tokens.push_token` devices via FCM, records status; invalid push tokens cleared |
| Cron fires / admin runs a command | `cron_logs` row (running / queued) → output, duration, status → `cron_masters` totals (`total_runs`, success / failed, average, last run); a one-time cron switches itself off |
| Any important change | admin: `z_application_logs` row (`admin_id`); client: one row in that module's `z_<module>_logs` (person = `created_by`) |
