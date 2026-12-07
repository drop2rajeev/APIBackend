# APIBackend — SaaS Business Management: Project Plan

> Created: 2026-12-02 · Stack: Laravel 13 (API only) + Vue.js (separate app) + MySQL 8 or PostgreSQL + Redis
> Reference architecture: `CPBackend/V3Backend` (layered Controller → Service → Repository, one class per **module**)

---

## 1. What we are building

A multi-tenant SaaS for small shops of any kind (medicine store, general store, electrical, furniture, tea shop …).

| Actor | What they do |
|---|---|
| **Super Admin** | Manages the platform: application settings (DB config), plans & pricing, all clients, their businesses, subscriptions and payments. |
| **Client** (account owner) | Pays the subscription, owns one or more **businesses**, sees everything across all of them. |
| **Employee** | Created by a client; works in **one or many** businesses of that client, with a role per business. |

Every operational record (order, purchase, invoice, stock movement…) carries `client_id`, `business_id` and `created_by`.

### Rule: keep it lean
Only the columns a shop needs today. Anything optional goes into a `settings` / `export_details` JSON column instead of new columns, and new tables only when a real feature needs them.

---

## 2. Functional scope

### Core (asked for)
1. **Procurement** — suppliers, purchase orders, receive goods (adds stock, batch + expiry optional).
2. **Stock** — stock per **warehouse** (a business can have several godowns), business-wide total per product, full movement ledger, manual adjustment (damage / expiry / count), transfers between warehouses.
3. **Low-stock warning** — per warehouse: `stocks.quantity <= stocks.low_stock_quantity`; list + dashboard count + notification.
4. **Sales** — orders (counter / POS style), walk-in or named customer.
5. **Invoices** — GST tax invoice generated from an order (PDF).
6. **Commercial invoices** — export invoice with currency, incoterms, ports, HS codes (PDF).
7. **Expense management** — client expenses, optionally tied to one business; type = stock, salary (with employee), business or other; payment method, optional bill attachment.
8. **Real product cost** — landed cost per purchase (price − discount + freight/other charges share), weighted-average cost per product, exact cost per batch → true revenue, margin and profit.
9. **Referral & commission** — (a) every user gets an auto-generated `referral_code`; whoever signs up with it stores the referrer in `referrer_user_id`. (b) A referrer party (electrician, doctor, agent …) earns a % of the **order amount**, payable once the order is fully paid.

### How real cost, margin and profit are calculated
| Term | Formula |
|---|---|
| Landed unit cost (purchase line) | `(unit_price × qty + share of purchase other_charges by line value) / qty` (+ GST only when the business has no GSTIN, since then tax is not recoverable) |
| Product cost (`products.cost_price`) | weighted average on every receipt: `(old_stock × old_cost + qty × landed_cost) / (old_stock + qty)`; batch products also keep the exact `product_batches.unit_cost` |
| Cost of an order line | snapshot `order_items.unit_cost` at confirm = batch cost, else product cost — later cost changes never rewrite old margins |
| Revenue | `orders.subtotal − orders.discount` (excluding tax) |
| Gross margin | `revenue − orders.cost_total` |
| Net order margin | `gross margin − orders.commission_total` |
| Net profit (period) | `Σ net order margin − Σ expenses` (returns reverse at their original cost) |

### Referral & commission (decided 2026-12-02)
**User referral (platform):** `users.referral_code` is generated automatically for every user; a sign-up with someone's code stores `users.referrer_user_id`. Rewards for referrals are not decided yet.

**Order commission (shop):** example — an electrician brings a retail customer to a shop on condition of 10% of the order.
- The electrician is a party with type `referrer` and `commission_rate = 10`.
- Order confirmed with `referrer_party_id` → `commissions` row `pending`, amount = `(subtotal − discount) × rate / 100` (order amount excluding tax; rate editable on the order).
- Order **fully paid** → commission becomes `payable` and is added to what the shop owes the referrer (`parties.balance_amount`).
- Payout = a `payments` row (`paid`, `reference_type = commission`) → commission `paid`. Order cancelled / returned → commission `cancelled`.

### Suggested additions (you asked "guide me if I missed something")
| # | Feature | Why a shop needs it | Phase |
|---|---|---|---|
| 1 | **Customers & suppliers (parties) with dues / khata** | Credit sales ("udhaar") and unpaid supplier bills are the #1 need for small shops. | Core |
| 2 | **Payments in / out** | Record partial payments against orders and purchases; drives dues. | Core |
| 3 | **Sales return & purchase return** | Goods come back; stock and dues must reverse. Designed in now (`type` column), built later. | 2 |
| 4 | **Batch & expiry tracking** | Mandatory for medicine stores; optional switch per product. | Core (optional per product) |
| 5 | **Expiry warning** | "Expiring in 30 days" list for pharmacies. | 2 |
| 6 | ~~Expenses~~ | Moved into core scope (#7 above). | — |
| 7 | **Dashboard & reports** | Today's sales, margin, net profit (P&L), commissions due, dues, low stock, GST summary (GSTR-1 style), stock valuation at real cost. | 2 |
| 8 | **Barcode / SKU search** | Fast billing. | Core (columns only) |
| 9 | **Quotation / estimate** | Furniture & electrical shops quote before selling. Can be an order with `status = draft`. | 2 |
| 10 | **Stock transfer between businesses** | Client with 2 shops moves goods. | 3 |
| 11 | **Notifications** | Low stock, expiry, subscription expiry (in-app + email; WhatsApp/SMS later). | 2 |
| 12 | **Activity / audit log** | Who changed what — needed once employees exist. | Core |
| 13 | **Platform invoice to client** | Client receives a receipt/GST invoice for every subscription payment. | With payments |
| 14 | **Coupons / referral on plans** | Growth tool for the super admin. | 3 |
| 15 | **Data export (Excel/CSV)** | Clients ask for it on day one. | 2 |

---

## 3. Subscription & payments

### Plans (decided: tiers × durations, all customisable by super admin, INR only)
- **Tiers** (`plans`): Base, Silver, Platinum … each with `max_businesses`, `max_users` and a `features` JSON for any other limit. Super admin can add, rename, disable tiers and change limits.
- **One simple `plans` table:** each row = tier + duration (1, 3, 6, 12, 24, 48 months) + price + strike price, with `max_users`, `max_warehouses`, `features`. Bought **per business**.
- **Free trial**: 1 month on sign-up, once per client; `SUBSCRIPTION` config sets `trial_days` and which tier's limits apply (`trial_plan_id`).

### Flow
1. **Sign-up** → `users` row (email verified first) + one `clients` row. The **first business** gets the 1-month trial `subscriptions` row; `businesses.subscription_ends_at` is updated for a fast check.
2. **Every request** → `EnsureSubscriptionActive` middleware reads `business:{id}:subscription` from Redis (no DB hit). Expired → login and read-only screens still work, writes return **402** with a "renew" message.
3. **Buy / renew** → client picks plan + gateway → backend creates a gateway order and a `subscription_payments` row (`created`) → frontend opens the Razorpay / PayPal checkout.
4. **Confirm** → gateway webhook (and the frontend callback, both idempotent) verifies the signature → payment `paid` → new `subscriptions` row starting at `max(now, current ends_at)` so unused days are never lost → update `clients.subscription_ends_at` → clear the Redis key.
5. **Reminders** → daily scheduled job emails clients 7 / 3 / 1 days before expiry and marks expired subscriptions.

### Gateways
- `PaymentGatewayContract` (`createOrder()`, `verify()`, `handleWebhook()`, `refund()`), one class per gateway: `RazorpayGateway`, `PaypalGateway` now; `PhonePeGateway`, `PaytmGateway` later — only a new class + a config row.
- Which gateways are enabled, their mode (sandbox/live) and display order: `system_configs` row `PAYMENT_GATEWAYS` (Redis-cached).
- **Credentials (keys, secrets, webhook secrets) only in `.env` → `config/services.php`**, never in the DB or seeders (same rule as V3).

---

## 4. Architecture (V3Backend pattern, module-based)

### Request flow
```
Route (routes/api.php → routes/{area}.php)
  → Middleware: Authenticate → ResolveTenant (client + X-Business-Id) → EnsureSubscriptionActive → CheckRole
  → {Module}Request          (one Form Request class per module, rules split per action)
  → {Module}Controller       (thin: validate, call service, respond via ApiResponses trait)
  → {Module}Service          (business logic, DB::transaction, cache invalidation, calls other modules' SERVICES)
  → {Module}Repository       (ALL queries of the module's tables, implements {Module}RepositoryContract)
  → Eloquent models
  → {Module}Resource         (JSON shape)
```

### "Module-based, not table-based" repository
One repository per **module**, owning every table of that module — e.g. `PurchaseRepository` queries `purchases` **and** `purchase_items`. No `PurchaseItemRepository`.
One Controller, one Service, one Request, one Repository (+ Contract) per module. List filters may use `{Module}FilterRequest` (V3 rule).

### Modules
| Module | Area | Tables owned |
|---|---|---|
| Auth | common | `users` (login side), tokens |
| SystemConfig | admin | `system_configs` |
| Plan | admin | `plans` |
| Client | admin | `clients` |
| Subscription | client + admin | `subscriptions`, `subscription_payments` |
| Business | client | `businesses`, `business_contracts`, `business_addresses`, `warehouses` |
| Employee | client | `users` (employees), `business_users` |
| Category | business | `categories` (product + expense types) |
| Product | business | `products`, `product_batches` (cost price lives here) |
| Stock | business | `warehouses`, `stocks`, `stock_movements` (per-warehouse stock, transfers, adjustments, ledger, low-stock, valuation) |
| Party | business | `parties` (customers, suppliers, referrers) |
| Purchase | business | `purchases`, `purchase_items` (landed cost) |
| Order | business | `orders`, `order_items` (cost + margin snapshot) |
| Commission | business | `commissions` (referral commission + bonus) |
| Expense | business | `expenses` |
| Invoice | business | `invoices` |
| Payment | business | `payments` (part payments for orders / purchases / commissions) |
| Dashboard / Report | both | read-only, no own tables |
| ApplicationLog | both | `z_application_log` |

Cross-module rule: a service calls **another module's service**, never its repository (e.g. `PurchaseService::receive()` → `StockService::addMovement()`, `OrderService::confirm()` → `CommissionService::createForOrder()`).

### Folder layout (same as V3)
```
app/
├── Contracts/{Module}RepositoryContract.php
├── Enums/                      # UserType, OrderStatus, StockMovementType …
├── Helpers/RedisHelper.php     # redis_remember / redis_forget / generate_redis_key (port from V3)
├── Http/
│   ├── Controllers/Controller.php            # uses ApiResponses
│   ├── Controllers/API/AuthController.php
│   ├── Controllers/API/V1/Admin/{Module}Controller.php
│   ├── Controllers/API/V1/Client/{Module}Controller.php
│   ├── Middleware/ (Authenticate, ResolveTenant, EnsureSubscriptionActive, CheckRole)
│   ├── Requests/{Module}Request.php
│   └── Resources/{Module}/…Resource.php
├── Models/{Area}/…
├── Repositories/BaseRepository.php + {Module}Repository.php
├── Services/BaseService.php + {Module}Service.php
├── Services/Payment/Gateways/{Gateway}Gateway.php
├── Traits/ApiResponses.php, BelongsToTenant.php
routes/api.php → admin.php, client.php, webhooks.php
```

### Multi-tenancy
- Single MySQL database, row-level isolation via `client_id` + `business_id`.
- `ResolveTenant` middleware: reads `X-Business-Id`, checks it against the user's allowed businesses (`user:{id}:businesses` in Redis), stores `TenantContext` (client_id, business_id, role).
- `BelongsToTenant` trait adds a global scope on tenant models and auto-fills `client_id`, `business_id`, `created_by` on create. Super admin bypasses the scope.
- Client owner → all businesses of the client; employee → only rows in `business_users`.

### API response format
Same `ApiResponses` trait as V3: `{ message, data, meta? }`, errors `{ message, data: {}, errors }`, empty list → "No Record Found".

### Fewer DB calls — Redis plan
| Redis key | Holds | TTL / invalidation |
|---|---|---|
| `systemConfig:{KEY}` | a `system_configs` row | 24h; cleared by `SystemConfig::setValue()` |
| `plans:active` | active plans list | 24h; cleared on plan save |
| `business:{id}:subscription` | `ends_at`, status, plan limits | until `ends_at` (max 24h); cleared on payment/renewal |
| `user:{id}:businesses` | `{business_id: role}` | 24h; cleared on employee/business change |
| `business:{id}:settings` | business row + settings JSON | 24h; cleared on business save |
| `business:{id}:categories` | product category dropdown | 24h; cleared on category save |
| `business:{id}:low_stock_count` | dashboard badge | cleared on any stock movement |
| `auth:session:{jti}` | JWT session (if JWT chosen) | token lifetime |

Target: a normal business request = **1–2 DB queries** (the module's own query), everything else from Redis.

### Application config in the DB (same concept as V3 `gbl_system_config`)
`system_configs` (`config_key`, `config_value` JSON) + `SystemConfig::getValue()/setValue()/refreshConfig()` with Redis, copied from V3. Example keys: `APP_SETTINGS`, `PAYMENT_GATEWAYS`, `SUBSCRIPTION` (trial days, reminder days, grace days), `INVOICE_DEFAULTS`, `MAIL_TEMPLATES`, `BUSINESS_TYPES`, `UNITS`, `DEFAULT_EXPENSE_CATEGORIES` (seeded into a new business: rent, electricity, salary, transport, maintenance, other), `LOGIN` (google / github sign-in, OTP channels per platform). Built so far (2026-12-07): `APP_SETTINGS` (maintenance, error_alert, retention, fcm, sms) and `LOGIN`; new settings join one of these as a section first.

---

## 5. Delivery phases

| Phase | Deliverable |
|---|---|
| **0. Foundation** | MySQL + Redis config, Sanctum/JWT, base classes ported from V3 (`Controller`, `ApiResponses`, `BaseService`, `BaseRepository`, `RedisHelper`, exception handler), `SystemConfig`, tenant middleware, all migrations + seeders. |
| **1. Accounts** | Auth (login, logout, forgot password), client sign-up + trial, Business CRUD, Employee CRUD with multi-business roles, super admin: clients, plans, system config. |
| **2. Catalogue & stock** | Categories, products (batch optional), opening stock **with cost**, adjustments, stock ledger with value, low-stock list. |
| **3. Procurement** | Suppliers (parties), purchase orders, other charges → landed cost, receive → stock in + weighted-average cost, supplier payments. |
| **4. Sales & commission** | Customers, referrers, orders with cost/margin snapshot, referral commission + bonus, payments in, dues, stock out. |
| **5. Expenses** | Expense categories, expenses client-wise / business-wise, bill attachment. |
| **6. Invoices** | Tax invoice + commercial invoice PDF from orders, numbering per business. |
| **7. Subscriptions live** | Razorpay + PayPal checkout, webhooks, renewal, reminders, platform receipts. |
| **8. Dashboard & reports** | Client and super-admin dashboards, margin & P&L, commission report, GST summary, exports. |
| **9. Next** | Returns, expiry alerts, transfers, coupons, PhonePe/Paytm. |

---

## 6. Decisions (2026-12-02)
| # | Topic | Decision |
|---|---|---|
| 1 | Migrations | Laravel migrations |
| 2 | Auth | Laravel Passport (OAuth2 apps with client_id / secret) + Socialite (GitHub, Google) |
| 3 | Products | Per business |
| 4 | Currency | INR only for now |
| 5 | Plans | Tiers (Base, Silver, Platinum …) with business / user limits, priced per duration — all customisable |
| 6 | Referral | `users.referral_code` (auto) + `users.referrer_user_id`; shop commission = % of the order amount, payable when the order is fully paid |
| 7 | Costing | Weighted-average cost, exact cost for batch products |
| 8 | Expenses | Client expenses, optionally per business; type stock / salary / business / other |
| 9 | Client accounts | One client account per user (`clients.owner_user_id` unique) — stops repeated free trials |
| 10 | GST pricing | Per business `settings.prices_include_tax` (retail default: prices include GST) |
| 11 | Negative stock | Per business `settings.allow_negative_stock`, default off (a sale above stock is refused) |
| 12 | Document numbers | No sequences table: per business per Indian financial year, next = highest in that FY + 1 under a lock (e.g. `INV/2026-27/0001`) |
| 13 | Deletes | Deleted product frees its SKU; a deleted user's email cannot sign up again |
| 14 | Commission reversal | Order cancelled after the commission was paid → commission cancelled, amount owed back by the referrer (`parties.balance_amount`) |

Schema audited and approved 2026-12-02 (fixes: one client per user, one commission per order, client GSTIN + billing address, HSN / unit snapshot on order lines).

### Build order
1. **DB architecture** — done (all tables migrated, 2026-12-02).
2. **Super admin** — Blade + Bootstrap web panel at `/admin` (session guard `admin`, separate `admins` table, created with `php artisan admin:create`): system config, apps (OAuth clients), maintenance, plans & prices, clients, cache control. Login/logout done 2026-12-02; system config, cron jobs, queue jobs done 2026-12-02; apps (OAuth) + maintenance done 2026-12-07. Next: plans & prices, clients, cache control.
3. **Client portal** (REST, `/api/v1/client`, verified email required) — sign-up + trial, businesses, employees, catalogue, stock, purchases, sales, invoices, expenses, commissions.
4. **Employee portal** (REST, `/api/v1/employee`, verified email required) — the client's businesses an employee is assigned to, with their role.

Still open: what a user earns for a referral sign-up.

See `02-Database-Architecture.md` for the full schema and `03-Platform-Architecture.md` for runtime, performance (2 s budget, workers), super-admin controls and notifications.
