# APIBackend — Database Architecture (MySQL 8 or PostgreSQL)

> Updated: 2026-12-07 (party addresses, credit notes, payment links, templates, client integrations, manual order commission, unique barcode, currency, departments & access, system business code, order audit, delivery charge) · One migration file: `database/migrations/2026_12_02_100000_create_application_tables.php` (top-down by hierarchy).
> Section 4 is **generated from the live schema** (every column has a DB comment) — regenerate it after any schema change.

---

## 1. Rules

| Rule | Detail |
|---|---|
| One file, hierarchy order | All application tables live in one migration, grouped LEVEL 0 → 5; a table always comes after the tables it points to. Laravel / Passport tables stay in their own files. |
| Database | Runs on **MySQL 8 and PostgreSQL**: portable Blueprint types only, JSON columns are `jsonb()`, no MySQL-only SQL. On pgsql `App\Database\CaseInsensitiveQueryBuilder` makes text `=`, `!=`, `IN`, `LIKE` case-insensitive. |
| Primary key | `{singular}_id`, e.g. `order_id`. |
| Foreign key names | End with the key they point to: `user_id`, `owner_user_id`, `referrer_user_id`, `employee_user_id`, `customer_party_id`, `supplier_party_id`, `referred_by_party_id`, `vendor_party_id`. Only `created_by` / `updated_by` are exempt. |
| Audit columns | **Every** application table: `created_at`, `updated_at`, `created_by`, `updated_by`. Level-0 tables point to `admins.admin_id`, all others to `users.user_id`. `created_by` is NULL only where sign-up, the system (webhook) or an admin creates the row. |
| Comments | Every table and every column has a DB comment explaining it; names are self-explanatory (`quantity`, `date_of_birth`, `reference_id`, `order_type` …). |
| Dates | `DATETIME`, never `TIMESTAMP` (ends 2038-01-19). Timezone: one source, `config/app.php` → `Asia/Kolkata`; the DB session follows it. |
| Money / quantity | `DECIMAL(12,2)` / `DECIMAL(12,3)`; rates `DECIMAL(5,2)`. |
| Emails | Never stored with a capital letter: each model's `email` mutator lowercases, and a CHECK `MD5(col) = MD5(LOWER(col))` on `users`, `admins`, `businesses`, `business_addresses.contact_email`, `parties`, `notifications.recipient`, `password_reset_tokens` blocks anything else (422). |
| Addresses | Clients and warehouses keep their address in their own columns; a business has `business_addresses` and a customer / supplier has `party_addresses` (any number, billing / delivery flags, one default). |
| Customer lookup | `parties` unique (business_id, phone): the mobile number typed in the client top bar finds exactly one customer. `products` unique (business_id, barcode): one scan finds one product. |
| Returns / exchange / refund | A return is an order (`order_type = return`, `parent_order_id` = the sale) with `return_status` requested → approved → received → refunded / rejected and `refund_method` cash / bank (money-out `payments`), credit_note (`credit_notes`) or exchange (a new sale whose `parent_order_id` is the return uses its value). Supplier returns mirror it on `purchases`. |
| Profit | Booked profit = `subtotal − discount − cost_total − commission_total`; **realised** profit = booked × collected ÷ `grand_total`, net of refunds. Cost, purchase rates, stock value, margin, profit, commission, vendor money and expenses go to the owner, that business's partners and employees whose access has **money** on (e.g. Accounts); every other response never contains them (plan §7 "Access"). |
| Employee sign-in | Business code + email + password: `businesses.business_code` picks the client, so a person working for two clients never sees both in one session. The code is **system-generated** on create (6 random chars, no 0/O/1/I/L), never typed, edited or reused. Owners sign in with email + password. |
| Access | Owner = whole account. `business_users.role` partner = owner-level for that business (not billing, partners, deleting, keys); employee = their `departments.permissions` (areas × none / view / edit / approve + `money`) plus personal `business_users.permissions`. Four departments seeded per client at sign-up (Management, Accounts, Sales counter, Warehouse); the owner edits or adds. Checked by the API on every request, never by the UI alone. |
| Order audit | Every order action (created, held, resumed, line / price / discount change, confirmed, payment, link sent, return step, cancelled, commission set, invoice printed / sent) is a `z_application_log` row (`module_name = order`, `business_id`, `record_id` = order id, old → new values); insert-only, shown as the order timeline; commission rows only to money viewers. |
| Referral vs commission | Referral is only recorded: `parties.referred_by_party_id` (like `users.referrer_user_id`), nothing is earned automatically. Commission is set by hand on an order (who + fixed ₹ or % of amount / profit) → one `commissions` row; internal, never printed. |
| Currency | `clients.currency_code` (default `INR` for every client); amounts carry no currency column of their own. |
| Templates | Tax invoice, commercial invoice, credit note, every email and every SMS / push text live in `templates`: `client_id` NULL = platform default (super admin, with preview), a client row = its customised copy. Resolve: business choice (`businesses.settings.templates`) → client copy for type + event → platform `is_default`. Never hard-coded in PHP / Blade. |
| Client credentials | A client's own SMS / email / push / gateway keys live in `client_integrations.credentials` (Laravel `encrypted` cast), masked in every response, never logged. Platform secrets stay in `.env`. |
| Snapshots | Orders and purchases freeze party + own-business details (incl. addresses) in `party_info` / `business_info` JSON at confirm, like V3 `client_info`; order lines freeze name / HSN / unit. Documents print from snapshots, never from live rows. |
| Delivery | `orders.delivery_method` pickup (default, `shipping_charge` 0) or delivery (needs a delivery address in `party_info`); the charge is prefilled from `businesses.settings.delivery` (`charge`, `free_above`) and editable per order. GST on it at the rate of the main item (composite supply), inside `tax_total`; it is not part of product margin (a courier bill is an expense). On a return it is refunded only if ticked. |
| Held bills | A bill parked at the counter is an `orders` row with `status = draft` (+ optional `hold_label`), no `order_no` and no stock movement; resume re-checks price and stock; confirm gives the number. |
| Document numbers | No sequences table: `purchase_no`, `order_no`, `invoice_no`, `credit_note_no` = per business per Indian financial year, next = highest in that FY + 1 under a row lock (e.g. `INV/2026-27/0001`); unique per business. |
| Soft delete | Master data only (users, clients, businesses, warehouses, products, parties, expenses). Transactions are cancelled, never deleted. A deleted product frees its SKU; a deleted user's email stays taken. |
| Model, not `DB::table()` | All queries go through Eloquent models. |

## 2. Hierarchy

```
LEVEL 0  admins ─┬─ admin_devices (push tokens)
                 ├─ admin_password_reset_tokens
                 ├─ system_configs
                 ├─ crons ─► cron_logs (registered crons + every run, scheduled or manual)
                 └─ plans (tier + duration + price, bought per business)
LEVEL 1  users ── owns 1 ──► clients ─► templates (client copies; client_id NULL = platform defaults)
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
LEVEL 5  z_application_log · notifications
```

A user can be a client owner (`clients.owner_user_id`, one account per user) **and** an employee of any business (`business_users`). Super admins are a separate table (`admins`) with their own session login.

## 3. Payments
- **Orders and purchases:** payment can be taken later, in full or in **any number of part payments** — each is a `payments` row (`reference_type` = order / purchase, `reference_id`); `paid_amount` and `payment_status` (unpaid → partial → paid) follow.
- **Subscriptions:** always paid in full through the gateway (`subscription_payments`), never part payments.

## 4. Table reference (generated)

### Level 0 · Super admin

#### 1. `admins`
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

#### 2. `admin_devices`
Push-notification devices of super admins (FCM tokens), registered from the admin panel

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `admin_device_id` | bigint |  |  | Primary key |
| `admin_id` | bigint |  | admins.admin_id | admins.admin_id owning the device |
| `device_token` | varchar(255) |  |  | FCM registration token of the browser / phone |
| `device_type` | enum: web,android,ios (default web) |  |  | Kind of device |
| `device_name` | varchar(100) | yes |  | Browser / phone name, e.g. Chrome on Linux |
| `last_used_at` | datetime | yes |  | Last time the token was registered or a push succeeded |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint | yes | admins.admin_id | admins.admin_id who created the row; NULL for seeders / console |
| `updated_by` | bigint | yes | admins.admin_id | admins.admin_id who last changed the row |

Keys: unique (device_token)

#### 3. `admin_password_reset_tokens`
Password reset tokens of super admins (forgot password on the /admin panel)

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `email` | varchar(150) |  |  | admins.email the reset link was sent to |
| `token` | varchar(255) |  |  | Hashed reset token |
| `created_at` | datetime | yes |  | When the link was issued; expires after 30 minutes |

#### 3a. `otps`
One-time codes (sign-in, verification ...) made by `App\Handlers\OtpHandler` (generate / isValid / verify / clear); the code itself is never stored and the handler never sends anything. Types are defined only in `OtpHandler::TYPES`.

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `otp_id` | bigint |  |  | Primary key |
| `recipient` | varchar(191) |  |  | Who the code is for: the email (lowercase) or phone the person types back |
| `type` | varchar(30) |  |  | One of OtpHandler::TYPES: admin_login, user_login, verify_email, verify_phone, reset_password, confirm_action |
| `code` | char(64) |  |  | Hashed code: HMAC-SHA256 of recipient + type + code with the app key; the code (4–10 digits, default 6) is never stored |
| `attempts` | tinyint (default 0) |  |  | Wrong codes entered against this row |
| `expires_at` | datetime |  |  | Code stops working after this (5 minutes after it was made) |
| `used_at` | datetime | yes |  | When it was used, or cleared because another code of the same recipient and type was used |
| `ip_address` | varchar(45) | yes |  | IP address that asked for it |
| `created_at` | datetime | yes |  | When the code was made |
| `updated_at` | datetime | yes |  | When the row last changed |
| `created_by` | bigint | yes |  | Always NULL: asked for before signing in (recipient says who) |
| `updated_by` | bigint | yes |  | Always NULL: changed only by entering a code |

Keys: index (recipient, type, expires_at) · index (created_at) — `otp:cleanup` (daily cron, `OtpHandler::deleteOldOtps()`) deletes expired / used rows older than 10 days (APP_SETTINGS.retention.otps_days). Changed 2026-12-07: `owner_type` / `owner_id` / `channel` replaced by `recipient` (codes work before an account exists; delivery is the caller's job).

#### 4. `system_configs`
Application settings stored in the database, cached in Redis; never secrets

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `config_id` | bigint |  |  | Primary key |
| `config_key` | varchar(100) |  |  | Setting name, e.g. APP_SETTINGS, LOGIN, SUBSCRIPTION |
| `config_value` | json |  |  | Setting value as JSON |
| `description` | varchar(255) | yes |  | What the setting controls, shown to the admin |
| `is_system` | tinyint(1) (default 0) |  |  | true = core setting the admin cannot delete |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint | yes | admins.admin_id | admins.admin_id who created the row; NULL for seeders / console |
| `updated_by` | bigint | yes | admins.admin_id | admins.admin_id who last changed the row |

Keys: unique (config_key)

#### 5. `crons`
Cron registry: an Artisan command + when it runs, with cached run totals (V3 sys_cron_master)

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `cron_id` | bigint |  |  | Primary key |
| `name` | varchar(150) |  |  | Readable name shown in the admin panel |
| `command` | varchar(255) |  |  | Artisan command with its options (never a shell command), e.g. queue:prune-failed --hours=168 |
| `frequency` | enum: daily,weekly,monthly,custom |  |  | How the schedule is described; details in schedule_config |
| `schedule_config` | json |  |  | daily {time}, weekly {days[0-6], time}, monthly {days[1-31], time}, custom {expression} (app timezone) |
| `without_overlapping` | tinyint(1) (default 1) |  |  | true = skip a tick while the previous run is still going |
| `run_in_background` | tinyint(1) (default 1) |  |  | true = run as a separate process so other crons are not held up |
| `is_one_time` | tinyint(1) (default 0) |  |  | true = switch itself off after the first run |
| `is_active` | tinyint(1) (default 1) |  |  | false = paused; the scheduler skips it |
| `total_runs` | int (default 0) |  |  | Number of finished runs |
| `success_count` | int (default 0) |  |  | Runs that succeeded |
| `failed_count` | int (default 0) |  |  | Runs that failed |
| `avg_duration_ms` | decimal(12,2) | yes |  | Average run time in milliseconds |
| `last_run_at` | datetime | yes |  | When it last started |
| `last_status` | enum: running,success,failed,stopped | yes |  | Outcome of the last run |
| `last_duration_ms` | int | yes |  | Duration of the last run in milliseconds |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint | yes | admins.admin_id | admins.admin_id who created the row; NULL for seeders / console |
| `updated_by` | bigint | yes | admins.admin_id | admins.admin_id who last changed the row |
| `deleted_at` | datetime | yes |  | Soft delete: removed from the registry, history kept |

Keys: index (is_active)

#### 6. `cron_logs`
Every command run, by the schedule or by hand from the admin panel, with output (V3 sys_cron_logs)

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `cron_log_id` | bigint |  |  | Primary key |
| `cron_id` | bigint | yes | crons.cron_id | crons.cron_id; NULL = ad-hoc command run from the admin panel |
| `command` | varchar(255) |  |  | Command exactly as it ran |
| `trigger_type` | enum: schedule,manual |  |  | schedule = by the cron, manual = Run from the admin panel |
| `status` | enum: queued,running,success,failed,stopped (default queued) |  |  | queued (manual, waiting for a worker) -> running -> success / failed; stopped = ended by an admin |
| `pid` | int | yes |  | OS process id while a manual run is going, so the admin panel can stop it |
| `started_at` | datetime | yes |  | When it started |
| `finished_at` | datetime | yes |  | When it finished |
| `duration_ms` | int | yes |  | Run time in milliseconds |
| `memory_mb` | decimal(8,2) | yes |  | Peak memory of the run process in MB (manual runs) |
| `output` | mediumtext | yes |  | Console output, last 64 KB |
| `error_text` | text | yes |  | Exception message when it failed |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint | yes | admins.admin_id | admins.admin_id who created the row; NULL for seeders / console |
| `updated_by` | bigint | yes | admins.admin_id | admins.admin_id who last changed the row |

Keys: index (cron_id, cron_log_id) · index (status, created_at) · index (created_at) — housekeeping retention

#### 7. `plans`
Subscription plans, bought per business; one row = tier + duration + price (INR)

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `plan_id` | bigint |  |  | Primary key |
| `plan_name` | varchar(50) |  |  | Tier name, e.g. Base, Silver, Platinum |
| `duration_months` | tinyint |  |  | Validity in months: 1, 3, 6, 12, 24 or 48 |
| `price` | decimal(10,2) |  |  | Price in INR |
| `strike_price` | decimal(10,2) | yes |  | Crossed-out original price shown next to the price |
| `max_users` | smallint | yes |  | Employees allowed in the business; NULL = unlimited |
| `max_warehouses` | smallint | yes |  | Warehouses allowed in the business; NULL = unlimited |
| `features` | json | yes |  | Any other limit / switch as JSON, e.g. {"sms_per_month": 500} |
| `is_active` | tinyint(1) (default 1) |  |  | false = hidden from sale |
| `sort_order` | tinyint (default 0) |  |  | Display order on the pricing page |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint | yes | admins.admin_id | admins.admin_id who created the row; NULL for seeders / console |
| `updated_by` | bigint | yes | admins.admin_id | admins.admin_id who last changed the row |

Keys: unique (plan_name, duration_months)

### Level 1 · User → Client

#### 8. `users`
One login per person: owns a client account (clients.owner_user_id) and/or works in businesses (business_users)

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `user_id` | bigint |  |  | Primary key |
| `name` | varchar(100) |  |  | Full name |
| `email` | varchar(150) |  |  | Login ID; required, unique, always lowercase |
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

Keys: unique (email) · unique (referral_code)

#### 9. `clients`
The paying account (tenant); one per user; owns businesses

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `client_id` | bigint |  |  | Primary key |
| `owner_user_id` | bigint |  | users.user_id | users.user_id owning this account; unique, so one account per user (stops repeated free trials) |
| `name` | varchar(150) |  |  | Account / company name |
| `gstin` | varchar(15) | yes |  | GST number, printed on the platform subscription invoice |
| `address_line1` | varchar(191) | yes |  | Billing address: building, street |
| `address_line2` | varchar(191) | yes |  | Billing address: area, landmark |
| `city` | varchar(100) | yes |  | Billing address: city |
| `state_code` | char(2) | yes |  | GST state code (e.g. 09 = Uttar Pradesh) |
| `pincode` | varchar(10) | yes |  | PIN code |
| `country_code` | char(2) (default IN) |  |  | ISO country code |
| `currency_code` | char(3) (default INR) |  |  | ISO currency of every amount of this client; INR for all clients today |
| `status` | enum: active,suspended (default active) |  |  | suspended = blocked by the super admin |
| `trial_used` | tinyint(1) (default 0) |  |  | true once the one free trial has been given (first business) |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint | yes | users.user_id | users.user_id who created the row; NULL when created by sign-up, the system or an admin |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |
| `deleted_at` | datetime | yes |  | Soft delete: hidden, kept for history |

Keys: unique (owner_user_id)

#### 9a. `templates`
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

#### 10. `businesses`
A client's shops; each business has its own subscription

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `business_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | clients.client_id | clients.client_id owning the business |
| `name` | varchar(150) |  |  | Business / shop name |
| `business_code` | varchar(10) |  |  | System-generated on create, never typed or changed, never reused: 6 random chars without 0/O/1/I/L (e.g. SHM7K2); employees sign in with it + email + password |
| `business_type` | varchar(30) |  |  | Kind of business (pharmacy, general, electrical, furniture, cafe, other); drives defaults |
| `email` | varchar(150) | yes |  | Default business email, always lowercase |
| `phone` | varchar(20) | yes |  | Default business phone |
| `gstin` | varchar(15) | yes |  | Business GST number, printed on tax invoices |
| `started_on` | date | yes |  | When the business started |
| `subscription_ends_at` | datetime | yes |  | End of the current subscription period; copied from subscriptions for a fast check |
| `settings` | json | yes |  | JSON options: prices_include_tax, allow_negative_stock, invoice footer, logo path, delivery {charge, free_above} ... |
| `is_active` | tinyint(1) (default 1) |  |  | false = business switched off |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint |  | users.user_id | users.user_id who created the row |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |
| `deleted_at` | datetime | yes |  | Soft delete: hidden, kept for history |

Keys: unique (business_code)

#### 10a. `client_integrations`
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

#### 11. `subscription_payments`
Gateway payments for a business subscription; always paid in full

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `subscription_payment_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | clients.client_id | clients.client_id paying |
| `business_id` | bigint |  | businesses.business_id | businesses.business_id the plan is bought for |
| `plan_id` | bigint |  | plans.plan_id | plans.plan_id bought |
| `gateway` | varchar(20) |  |  | Payment gateway: razorpay, paypal (later phonepe, paytm) |
| `gateway_order_id` | varchar(100) |  |  | Order ID created at the gateway |
| `gateway_payment_id` | varchar(100) | yes |  | Payment ID returned by the gateway on success |
| `amount` | decimal(10,2) |  |  | Amount charged |
| `currency` | char(3) (default INR) |  |  | ISO currency code |
| `payment_status` | enum: created,paid,failed,refunded (default created) |  |  | created -> paid / failed; refunded later if returned |
| `gateway_response` | json | yes |  | Last verified gateway payload, kept as proof |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint | yes | users.user_id | users.user_id who created the row; NULL when created by sign-up, the system or an admin |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |

Keys: unique (gateway, gateway_order_id)

#### 12. `subscriptions`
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

Keys: index (business_id, ends_at)

#### 13. `business_contracts`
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

#### 14. `business_addresses`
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

#### 15. `warehouses`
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

#### 15a. `departments`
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

#### 16. `business_users`
People who work in a business; one user can work in many businesses, with access in each

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `business_user_id` | bigint |  |  | Primary key |
| `business_id` | bigint |  | businesses.business_id | businesses.business_id |
| `user_id` | bigint |  | users.user_id | users.user_id of the employee |
| `role` | enum: partner,employee |  |  | partner = owner-level incl. money data, minus billing / partners / deleting / keys; employee = access from department_id (+ permissions). The owner (clients.owner_user_id) is never listed here |
| `department_id` | bigint | yes | departments.department_id | departments.department_id giving an employee their access; NULL for partners |
| `permissions` | json | yes |  | Personal changes on top of the department, same shape; NULL = exactly the department |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint |  | users.user_id | users.user_id who created the row |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |

Keys: unique (business_id, user_id)

#### 17. `categories`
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

#### 18. `products`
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

#### 19. `stocks`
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

#### 20. `product_batches`
Batches with expiry and exact cost, for products with track_batch = true; one batch can be split across warehouses

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `batch_id` | bigint |  |  | Primary key |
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

#### 21. `stock_movements`
Ledger of every stock in / out per warehouse; rows are never edited

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `stock_movement_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | clients.client_id | clients.client_id |
| `business_id` | bigint |  | businesses.business_id | businesses.business_id |
| `warehouse_id` | bigint |  | warehouses.warehouse_id | warehouses.warehouse_id where stock moved |
| `product_id` | bigint |  | products.product_id | products.product_id |
| `batch_id` | bigint | yes | product_batches.batch_id | product_batches.batch_id, for batch-tracked products |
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

#### 22. `parties`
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

#### 22a. `party_addresses`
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

#### 23. `purchases`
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
| `purchase_no` | varchar(30) |  |  | Purchase number, per business per financial year |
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

Keys: index (business_id, purchase_date) · index (business_id, supplier_party_id) · unique (business_id, purchase_no)

#### 24. `purchase_items`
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

#### 25. `orders`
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

Keys: index (business_id, created_by) · index (business_id, customer_party_id) · index (business_id, order_date) · index (business_id, status) · index (client_id, order_date) · unique (business_id, order_no)

#### 26. `order_items`
Lines of an order

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `order_item_id` | bigint |  |  | Primary key |
| `order_id` | bigint |  | orders.order_id | orders.order_id |
| `product_id` | bigint |  | products.product_id | products.product_id |
| `batch_id` | bigint | yes | product_batches.batch_id | product_batches.batch_id sold from |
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
| `is_restocked` | tinyint(1) (default 1) |  |  | Return lines: false = damaged / expired, written off instead of going back to stock |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint |  | users.user_id | users.user_id who created the row |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |

#### 27. `invoices`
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

Keys: unique (business_id, invoice_type, invoice_no)

#### 27a. `credit_notes`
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

Keys: index (party_id, status) · unique (business_id, credit_note_no)

#### 28. `payments`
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
| `payment_date` | date |  |  | Date of payment |
| `remarks` | varchar(255) | yes |  | Free-text remarks |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint |  | users.user_id | users.user_id who created the row |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |

Keys: index (business_id, party_id) · index (business_id, payment_date) · index (reference_type, reference_id)

#### 29. `commissions`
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

#### 29a. `payment_links`
Payment links created on the client's own gateway (Razorpay / PhonePe); the paid webhook records a payment

| Column | Type | Null | Points to | Purpose |
|---|---|---|---|---|
| `payment_link_id` | bigint |  |  | Primary key |
| `client_id` | bigint |  | clients.client_id | clients.client_id |
| `business_id` | bigint |  | businesses.business_id | businesses.business_id |
| `party_id` | bigint | yes | parties.party_id | parties.party_id it was sent to |
| `order_id` | bigint | yes | orders.order_id | orders.order_id it collects for; NULL = on-account |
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

#### 30. `expenses`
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

#### 31. `z_application_log`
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

Keys: index (business_id, module_name, record_id) · index (client_id, created_at) · index (module_name, record_id) — admin Audit log · index (created_at) — retention

#### 32. `notifications`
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
| `attempt_count` | tinyint (default 0) |  |  | Number of send attempts |
| `sent_at` | datetime | yes |  | When it was delivered to the provider |
| `read_at` | datetime | yes |  | When the user read it (push only; the bell in the client panel) |
| `created_at` | datetime | yes |  | When the row was created |
| `updated_at` | datetime | yes |  | When the row was last changed |
| `created_by` | bigint | yes | users.user_id | users.user_id who created the row; NULL when created by sign-up, the system or an admin |
| `updated_by` | bigint | yes | users.user_id | users.user_id who last changed the row |

Keys: index (admin_id, read_at) · index (client_id, created_at) · index (status, created_at) · index (user_id, channel, read_at) · index (created_at) — retention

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
| Cron fires / admin runs a command | `cron_logs` row (running / queued) → output, duration, status → `crons` totals (`total_runs`, success / failed, average, last run); a one-time cron switches itself off |
| Any important change | `z_application_log` row (user via `created_by`, or `admin_id`) |
