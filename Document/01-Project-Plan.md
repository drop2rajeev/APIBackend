# APIBackend — SaaS Business Management: Project Plan

> Created: 2026-12-02 · Stack: Laravel 13 (API only) + Vue.js (separate app) + MySQL 8 or PostgreSQL + Redis
> Reference architecture: `CPBackend/V3Backend` (layered Controller → Service, one class per **module**; no repository layer — queries live in the Service or on the Model)
> Updated 2026-12-07: requirements v2 (§7), page designs in `Document/design/` (open `Document/design/index.html`).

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
9. **Referral & commission (revised 2026-12-07)** — referral is only **recorded**: `users.referrer_user_id` for sign-ups, `parties.referred_by_party_id` for customers (who brought whom; a report, no automatic reward). Commission is **set by hand on each order** — who gets it (any party: electrician, doctor, agent) and how much (fixed ₹, or % of amount / profit as a helper; the ₹ amount is saved). It is internal: a collapsed section on the sale screen, owner and partners only, never on invoices or anything the customer sees; payable once the order is fully paid.
10. **Customers with many addresses** — billing / delivery addresses per customer, one default; typing a mobile number in the top bar opens the sale with everything about that customer.
11. **Credit notes** — from a sales return or manually; offered automatically on the customer's next order (part use allowed, optional expiry); printable from a template.
12. **Payment links & vendor payments** — through the client's own Razorpay / PhonePe; a paid link records the payment on the order by webhook; vendors paid by cash / UPI / bank or gateway payout.
13. **Templates in the DB** — tax invoice, commercial invoice, credit note, every email and SMS text: platform defaults set by the super admin (with preview), each client picks one or customises its copy.
14. **Client integrations** — the client's own SMS / email / push / gateway credentials (encrypted) for messages and payments to its customers.
15. **Dashboards** — all businesses by default with a business dropdown; most selling products, low stock, dues, margin, net profit.
16. **Returns, exchanges, refunds** — customer returns with status (requested → approved → received → refunded / rejected), refund by cash, bank transfer, credit note or exchange (new sale using the returned value, difference collected or refunded); damaged items written off instead of restocked; supplier returns the same way (refund or vendor credit).
17. **Many payments per order** — part payments in any mix (cash, UPI, card, bank, payment link, credit note); refunds are money-out rows.
18. **Realised profit, owner, partners, Accounts** — profit and margin shown on what was actually collected (booked × collected ÷ total, net of refunds and commission) next to booked profit; cost, profit and margin are visible to the owner, partners and employees with money access (Accounts) only (the API leaves them out for everyone else).
19. **Barcodes** — any USB / Bluetooth scanner (acts as a keyboard) works on sale, purchase, stock count and transfer; products without a barcode get one generated (EAN-13 in the in-store range starting `2`, from the product id; Code 128 of the SKU as an option) and labels are printed (50×25 mm thermal or A4 sheets).
20. **Keyboard first** — the same shortcuts everywhere (`/` sale by mobile, F2 product / scan, F4 customer, F6 hold bill, F7 held bills, F8 payment, F9 / Ctrl+Enter confirm, Alt+N new, Esc close, `?` help).
21. **Staff** — owner, partners, and employees in **departments** (Management, Accounts, Sales counter, Warehouse — editable, the owner can add more); each department = areas × level + money data (see Access below). One person can work in several businesses and for several clients, and signs in with **business code + email + password**; the code is system-generated.
22. **Hold / park bill** — at a busy counter the cashier parks the current bill (F6) as a draft — customer and items kept, optional label like "Token 7" — serves the next customer, and resumes it later (F7, from any counter of that business). No order number and no stock movement until confirm; prices and stock are re-checked on resume.
23. **Delivery charge** — every order is **self pickup, ₹0** by default; choosing *Home delivery* needs a delivery address and adds a shipping charge (prefilled from the business default — fixed ₹ and "free above ₹X" — and editable on the order). It prints on the invoice as its own line with GST at the main item's rate, counts in the grand total, and is logged in the order timeline (`delivery_changed`).
24. **Financial year** — each client picks the month its year starts (default **1 April – 31 March**, as Indian GST law expects); invoice / order / credit-note / purchase numbers restart and "This FY" reports follow it. Locked once the first numbered document exists, so numbering never breaks mid-year.
25. **Sign-in ID** — every client and employee signs in with email only (employees add the business code); no username, and the phone is unique contact data, never a sign-in or verified. Emails are always saved in lowercase and checked (format, unique; email verified by link).
26. **Client referral (no commission)** — every user has a system-generated referral code and an invite link (`/signup?ref=CODE`); the sign-up form fills the code in from the link or takes it typed. It only records who referred whom; a referral programme with rewards can be designed later.
27. **Business logo & platform copyright** — each business uploads its logo next to its name (app header, invoices, emails). The copyright line ("© 2026 <SaaS company>. All rights reserved.") always names the software company, set by the super admin in System config → Brand; clients cannot edit or remove it.

### How real cost, margin and profit are calculated
| Term | Formula |
|---|---|
| Landed unit cost (purchase line) | `(unit_price × qty + share of purchase other_charges by line value) / qty` (+ GST only when the business has no GSTIN, since then tax is not recoverable) |
| Product cost (`products.cost_price`) | weighted average on every receipt: `(old_stock × old_cost + qty × landed_cost) / (old_stock + qty)`; batch products also keep the exact `product_batches.unit_cost` |
| Cost of an order line | snapshot `order_items.unit_cost` at confirm = batch cost, else product cost — later cost changes never rewrite old margins |
| Revenue | `orders.subtotal − orders.discount` (excluding tax) |
| Gross margin | `revenue − orders.cost_total` |
| Net order margin (booked) | `gross margin − orders.commission_total` |
| Realised order profit | `net order margin × paid_amount ÷ grand_total` (refunds reduce `paid_amount`; a fully paid order realises all of it) |
| Net profit (period) | `Σ realised order profit − Σ expenses` (returns reverse at their original cost); booked version available as a toggle |
| Who sees it | Owner, partners and employees whose department has money on (Accounts); every other response leaves cost, margin and profit out |

### Referral & commission (revised 2026-12-07)
**Referral = record only.** Platform: `users.referral_code` (auto) + `users.referrer_user_id` at sign-up. Shop: a customer's `parties.referred_by_party_id` (another customer or a contact such as a doctor). Nothing is earned automatically; a report shows who brought whom.

**Commission = set by hand on the order.** On the sale screen (collapsed "Internal · commission", **owner and partners only**): commission to (any party) + amount (fixed ₹, or % of amount / profit as a calculator) → one `commissions` row (`pending`) and `orders.commission_total`.
- Order **fully paid** → commission `payable`, added to what the shop owes that party (`parties.balance_amount`).
- Payout = a `payments` row (`paid`, `reference_type = commission`) → commission `paid`. Order cancelled / fully returned → commission `cancelled` (part return → reduced).
- Never printed on invoices, payment links or messages to the customer.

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
- **Tiers** (`plans`): Base, Silver, Platinum … each with `max_users`, `max_warehouses` and a `features` JSON (plans are bought per business, so there is no business limit) for any other limit. Super admin can add, rename, disable tiers and change limits.
- **One simple `plans` table:** each row = tier + duration (1, 3, 6, 12, 24, 48 months) + price + strike price, with `max_users`, `max_warehouses`, `features`. Bought **per business**.
- **Free trial**: once per client, on its first business; it is the one `plans.is_trial` row (seeded 30 days), whose days (7 / 15 / 30 / 365 / any) and limits the super admin sets in Plans & prices (off = no trial). A change applies to new trials only (decided 2026-12-09).

### Flow
1. **Sign-up** → `users` row (email verified first) + one `clients` row. The **first business** gets the 1-month trial `subscriptions` row; `businesses.subscription_ends_at` is updated for a fast check.
2. **Every request** → `EnsureSubscriptionActive` middleware reads `business:{id}:subscription` from Redis (no DB hit). Expired → employees are refused for that business ("ask the owner to renew"); the owner keeps read-only screens and the renew page.
3. **Buy / renew** → client picks plan + gateway → backend creates a gateway order and a `subscription_payments` row (`created`) → frontend opens the Razorpay / PayPal checkout.
4. **Confirm** → gateway webhook (and the frontend callback, both idempotent) verifies the signature → payment `paid` → new `subscriptions` row starting at `max(now, current ends_at)` so unused days are never lost → update `businesses.subscription_ends_at` → clear the Redis key. Upgrade credit = `amount_paid` × remaining ÷ total days of the current period (trial = 0).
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
  → Middleware: Authenticate → ResolveTenant (token's bound client + X-Business-Id) → EnsureSubscriptionActive → area check `can(area, level)` in the Request / Service
  → {Module}Request          (one Form Request class per module, rules split per action)
  → {Module}Controller       (thin: validate, call service, respond via ApiResponses trait)
  → {Module}Service          (business logic, DB::transaction, cache invalidation, calls other modules' SERVICES)
  → Eloquent models
  → {Module}Resource         (JSON shape)
```

### Module-based, no repository
The module's Service queries every table of that module — e.g. `PurchaseService` queries `purchases` **and** `purchase_items` (`$this->applyFilters()` from `BaseService` for WHERE lists). No Repository, no Contract.
One Controller, one Service, one Request per module. List filters may use `{Module}FilterRequest` (V3 rule).

### Modules
| Module | Area | Tables owned |
|---|---|---|
| Auth | common | `users` (login side), tokens |
| SystemConfig | admin | `system_configs` |
| Plan | admin | `plans` |
| Client | admin | `clients` |
| Subscription | client + admin | `subscriptions`, `subscription_payments` |
| Business | client | `businesses`, `business_contracts`, `business_addresses`, `warehouses` |
| Employee | client | `users`, `employees` |
| Category | business | `categories` (product + expense types) |
| Product | business | `products`, `product_batches` (cost price lives here) |
| Stock | business | `warehouses`, `stocks`, `stock_movements` (per-warehouse stock, transfers, adjustments, ledger, low-stock, valuation) |
| Party | business | `parties` (customers, suppliers, referrers), `party_addresses` |
| Purchase | business | `purchases`, `purchase_items` (landed cost) |
| Order | business | `orders`, `order_items` (cost + margin snapshot) |
| Commission | business | `commissions` (referral commission + bonus) |
| Expense | business | `expenses` |
| Invoice | business | `invoices` |
| Payment | business | `payments` (part payments for orders / purchases / commissions) |
| CreditNote | business | `credit_notes` |
| PaymentLink | business | `payment_links` (gateway webhooks via `routes/webhooks.php`) |
| Template | admin + client | `templates` (platform defaults + client copies) |
| Integration | client | `client_integrations` |
| Dashboard / Report | both | read-only, no own tables |
| ApplicationLog / ModuleLog | both | `z_application_logs` (admin) · one `z_<module>_logs` per client module |

Cross-module rule: a service calls **another module's service**, never that module's tables directly (e.g. `PurchaseService::receive()` → `StockService::addMovement()`, `OrderService::confirm()` → `CommissionService::createForOrder()`).

### Folder layout (same as V3)
```
app/
├── Enums/                      # UserType, OrderStatus, StockMovementType …
├── Helpers/RedisHelper.php     # redis_remember / redis_forget / generate_redis_key (port from V3)
├── Http/
│   ├── Controllers/Controller.php            # uses ApiResponses
│   ├── Controllers/API/V1/AuthController.php          # shared by every portal (root)
│   ├── Controllers/API/V1/Admin/{Module}Controller.php # admin panel only
│   ├── Controllers/API/V1/Client/{Module}Controller.php # client portal only
│   ├── Middleware/ (Authenticate, ResolveTenant, EnsureSubscriptionActive, SecurityHeaders)
│   ├── Requests/{Admin|Client}/{Module}Request.php     # root only when shared (AuthRequest)
│   └── Resources/{Module}/…Resource.php
├── Models/{Area}/…
├── Services/BaseService.php + shared {Module}Service.php (AuthService, PlanService, AuditLogService)
├── Services/{Admin|Client}/{Module}Service.php     # one portal only
├── Services/Payment/Gateways/{Gateway}Gateway.php
├── Traits/ApiResponses.php, BelongsToTenant.php
routes/api.php → admin.php, client.php, webhooks.php
```

### Multi-tenancy
- Single MySQL database, row-level isolation via `client_id` + `business_id`.
- `workplace` middleware (`EnsureWorkplace`, built 2026-12-09): the client is the token's `personal_access_tokens.bound_client_id` (NULL = not chosen yet: only `workplace:setup` routes); modes `setup` / staff (default) / `owner`; reads the cached access map (`user:{id}:client:{client_id}:access`), no DB query; sets the request's `client_id` and `access`.
- `BelongsToTenant` trait adds a global scope on tenant models and auto-fills `client_id`, `business_id`, `created_by` on create. The scope **fails closed**: no tenant context → exception; super-admin code calls `withoutTenant()` explicitly; queued jobs carry client_id, business ids and canSeeMoney.
- Client owner → all businesses of the client; employee → only rows in `employees`.

### API response format
Same `ApiResponses` trait as V3: `{ message, data, meta? }`, errors `{ message, data: {}, errors }`, empty list → "No Record Found".

### Fewer DB calls — Redis plan
| Redis key | Holds | TTL / invalidation |
|---|---|---|
| `systemConfig:{KEY}` | a `system_configs` row | 24h; cleared by `SystemConfig::setValue()` |
| `plans:active` | active plans list | 24h; cleared on plan save |
| `business:{id}:subscription` | `ends_at`, status, plan limits | until `ends_at` (max 24h); cleared on payment/renewal |
| `user:{id}:client:{client_id}:access` | `{business_id: {role, areas, money}}` | 24h; a per-client version key is bumped on any department / employees / business change, so edits apply on the next request |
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
| **0. Foundation** | MySQL + Redis config, Sanctum/JWT, base classes ported from V3 (`Controller`, `ApiResponses`, `BaseService`, `RedisHelper`, exception handler), `SystemConfig`, tenant middleware, all migrations + seeders. |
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
| 9 | Client accounts | One client account per user (`clients.user_id` unique) — stops repeated free trials |
| 10 | GST pricing | Per business `settings.prices_include_tax` (retail default: prices include GST) |
| 11 | Negative stock | Per business `settings.allow_negative_stock`, default off (a sale above stock is refused) |
| 12 | Document numbers | No sequences table: per business per Indian financial year, next = highest in that FY + 1 under a lock (e.g. `INV/2026-27/0001`) |
| 13 | Deletes | Deleted product frees its SKU; a deleted user's email cannot sign up again |
| 14 | Commission reversal | Order cancelled after the commission was paid → commission cancelled, amount owed back by the referrer (`parties.balance_amount`) |
| 15 | Commission basis (2026-12-07) | Order amount (excl. tax) or order profit (amount − real cost), per referrer, default in business settings; frozen on the commission row |
| 16 | Customer addresses | `party_addresses`, many per customer / supplier, one default; the order copies the chosen ones into `party_info` |
| 17 | Credit notes | Own table, used as a payment method on orders (part use, optional expiry); sources: return, manual (an exchange = a return credit note applied at once) |
| 18 | Templates | All document / email / SMS / push content in `templates`; platform defaults by the super admin with preview; client copies |
| 19 | Client credentials | `client_integrations`, encrypted; platform secrets stay in `.env` |
| 20 | Currency | `clients.currency_code`, INR for every client today |
| 21 | Customers per business | Unique mobile per business (a client with two shops has the customer once per shop) |
| 22 | Referral / commission (revises 6 + 15) | Referral recorded only (`parties.referred_by_party_id`); commission typed per order (who + amount), internal, money viewers only |
| 23 | Returns | Return = order (`order_type = return`) with `return_status` + `refund_method` (cash / bank / credit_note / exchange); supplier returns on `purchases` |
| 24 | Profit shown | Realised (collected) by default, booked as a toggle; money viewers only (owner, partners, money-on departments) |
| 25 | Barcode | Unique per business; generated EAN-13 `2…` when missing; labels as browser SVG print |
| 26 | Employee login | Email + password like everyone; the sign-in is bound to one workplace (client), chosen after sign-in and switched without a password (2026-12-09; replaced the business-code login) |
| 27 | Sensitive data | Cost, margin, profit, commission, vendor money, expenses = owner + partners + employees whose access has money on (Accounts); the API drops these fields for everyone else |
| 28 | Held bills | Draft order without number or stock effect; `hold_label`; F6 hold / F7 resume; shared across counters |
| 29 | Access | Owner (account); partner (owner-level per business, minus billing / partners / deleting / keys); employee = department (`departments.permissions`: areas × none / view / edit / approve + money) + personal changes; 4 departments seeded per client, editable |
| 33 | Delivery charge | `orders.delivery_method` pickup (default, ₹0) / delivery; `shipping_charge` prefilled from the business default (charge, free above ₹X), editable per order; GST at the main item rate; not in product margin; refunded on return only if ticked |
| 34 | Financial year | Per client, `clients.fy_start_month` (default 1 April – 31 March); used for document numbers, reports and "This FY"; editable only before the first numbered document, later only by the super admin from the next FY start |
| 35 | Sign-in ID | Sign-in with email only (everyone); no username; phone unique, not verified, never a sign-in; emails always lowercase |
| 36 | Client referral | Every user gets a system-generated 10-char `referral_code` (UniqueCode trait: random, no 0/O/1/I/L, never reused or changed); a new client types it or it is auto-filled from `signup?ref=CODE`; only `users.referrer_user_id` is recorded (once, never rewritten); valid / not-found only, the referrer's name is never shown; **no commission or reward** — a referral programme is a later, separate feature |
| 37 | Branding | Client: business name + logo (`businesses.logo_path`); copyright always the SaaS company's, from `APP_SETTINGS.brand` (admin → System config → Brand), shown in every app footer, email and document, never editable by a client |
| 30 | Business code | System-generated on create (10 chars, no 0/O/1/I/L), never typed, edited or reused; not a secret — the password is |
| 31 | Order audit | Every order action → `z_order_logs`, insert-only, shown as the order timeline |
| 32 | Security / speed / cost | §7 "Security review", "Speed & cost budgets", "Easy for non-technical owners" are build rules: a change that breaks one is not merged |

Schema audited and approved 2026-12-02 (fixes: one client per user, one commission per order, client GSTIN + billing address, HSN / unit snapshot on order lines).

### Build order
1. **DB architecture** — done (all tables migrated, 2026-12-02).
1a. **Page designs** — done 2026-12-07 (`Document/design/`, client + admin, light / dark, URL state); review, then build from them.
2. **Super admin** — admin **API** (`/api/v1/admin`, Passport app with provider `admins`); the Blade + Bootstrap panel at `/admin` is a temporary frontend until the React admin (session guard `admin`, separate `admins` table, created with `php artisan admin:create`): system config, apps (OAuth clients), maintenance, plans & prices, clients, cache control. Login/logout done 2026-12-02; system config, cron jobs, queue jobs done 2026-12-02; apps (OAuth) + maintenance done 2026-12-07. Next: plans & prices, templates (defaults + preview), clients, subscriptions, cache control.
3. **Client portal** (REST, `/api/v1/client`, verified email required) — sign-up + trial, businesses, employees, catalogue, stock, purchases, sales, invoices, expenses, commissions. Accounts (sign-up, workplaces, businesses, staff, departments, settings, History) done 2026-12-10; Phase 2 catalogue & stock done 2026-12-10: categories (Products → Categories tab; one holding products cannot be deleted), products (list / lookup by scan / add / edit / in-store barcode / delete with no stock; cost, margin, value only with money access; History tab), stock (per warehouse, low-stock level, ledger, opening stock once per warehouse, adjustments with Stock = Approve; weighted-average cost). Not yet: transfers, stock take, approval queue for adjustments, bulk import, label printing. Parties done 2026-12-10: customers (with referrers) and vendors over one `parties` table, per business (the customers design said client-wide; the schema's per-business table was kept), addresses with one default, History tab; a vendor's dues only with money access. Not yet: customer KPIs / orders / payments tabs (come with sales), GSTIN lookup, vendor bank / UPI details. Purchases done 2026-12-10: drafts (rates only from money access), receive (number per FY, snapshots, stock in at landed cost, vendor owed), cancel draft, History; the first numbered purchase locks the FY start. Not yet: purchase orders (`ordered`), returns, vendor payments, low-stock → draft, bulk scan. Payments done 2026-12-10: against a purchase or on account, Idempotency-Key, reversals (Approve), period summary; money out only with money access. Sales done 2026-12-10: sale counter (scan, customer or walk-in, delivery, line + bill discount, GST worked back from inclusive prices, held bills F6, confirm F9 with split payments in one request, Idempotency-Key), Orders list (held / confirmed / cancelled, payment filter, margin for money viewers), order page (snapshot, payments, take payment, cancel, timeline). Returns and credit notes done 2026-12-10: return from the order page (lines, quantity left, back on shelf or written off, reason) → approve / reject (Approve on Orders) → goods received (stock back at sale cost) → refund by cash, bank, credit note or kept on account; Returns page and return page; credit notes from returns or by hand (Approve), spent in parts at the counter (chips on the sale screen), expiry by date. Not yet: exchange in one step (today: refund as credit note, spend it on the new sale), supplier returns, credit note printing. Invoices done 2026-12-10: tax invoice issued on confirm (own series INV/…), cancelled with its order (number kept); invoice and credit-note pages from the snapshot through the template (`templates` table, platform defaults seeded, `TemplateHandler` placeholder renderer, values escaped), CGST / SGST or IGST by place of supply, HSN summary, amount in words, copyright outside the template; printed by the browser (Save as PDF). Not yet: template editor (super admin) and client copies, commercial invoice, e-invoice, sending by email / WhatsApp. Commissions done 2026-12-10: set on a confirmed order by owner / partners (fixed ₹, % of amount or % of profit, live preview), payable when the order is fully paid (party owed), lowered pro rata by returns, cancelled with the order, paid out from the Commissions page (one money-out payment each; reversal makes it payable again); money viewers only, on the order timeline. Not yet: setting it on the sale screen before confirm. Expenses done 2026-12-10: per business, type + typed category (own ones offered first), optional vendor or salary employee, GST part of the amount, bill photo (WebP) / PDF on the private disk streamed through the API, period / type / category filters with totals per category, history, soft delete; Expenses access + money only. Not yet: client-wide expenses (with the P&L split), recurring expenses. Dashboard & reports done 2026-12-10: dashboard on Home (this business or all businesses with Reports = View; sales without GST after returns, margin / net profit / payables / commission due only with money in every business shown, receivable, low stock, held bills, sales by day, best sellers; cached 60 s), Reports page with tabs Sales, Products (margin with money), Profit & loss (booked basis), GST (output / input by rate, expense GST, net payable), Stock value (at weighted-average cost), Dues, Referrals; period presets (today, 7 / 30 days, month, FY) or custom up to a year, in the URL. Read from indexed columns, no summary tables yet. Not yet: realised-basis P&L, CGST / SGST / IGST split and GSTR-1 export, exports (xlsx / csv / pdf via the queue), client-wide expenses in P&L. Payment links done 2026-12-10: owner connects the company's own Razorpay (Settings → Integrations; keys encrypted, masked, tested before switching on, webhook URL to paste), a Payment link button on an order with money due (Razorpay texts / emails it, link copied for WhatsApp), Payment links page (waiting / paid / expired / cancelled, copy, cancel), signed webhook records the payment once on the order (or on account if the order was settled meanwhile). Not yet: PhonePe, SMS / email / push providers, sending through the client's own SMS / WhatsApp. Next: the admin side (template editor with preview, client dashboard).
4. **Employee portal** (REST, `/api/v1/employee`, verified email required) — the client's businesses an employee is assigned to, with their department's access. Built only after the whole client portal is done (decided 2026-12-09); employee sign-in (business code + email + password) comes with it.

Still open: what a user earns for a referral sign-up.

---

## 7. Requirements v2 (2026-12-07) → where each lives

| Requirement | Design page (`Document/design/`) | Data |
|---|---|---|
| Client self sign-up, registers businesses on a per-business plan | `client/signup`, `verify`, `onboarding` (?step=), `businesses`, `subscription` | `users`, `clients`, `businesses`, `subscriptions`, `subscription_payments` |
| Profile, businesses, stock, employees, vendors, expenses | `client/settings?tab=profile`, `business`, `stock`, `employees`, `vendors`, `vendor`, `expenses` | existing tables |
| Pay vendors through the client's gateway | `client/vendor?tab=payments` | `payments` (`gateway`), `client_integrations` (payment) |
| Credit notes, applied automatically when available | `client/credit-notes`, `pos` (apply), `order` | `credit_notes`, `payments` (`credit_note`) |
| Send payment link | `client/payment-links`, `pos`, `order` | `payment_links` → `payments` |
| Referral captured; commission set per order (who + how much), owner and partners only | `client/customer` (referred by), `pos` (collapsed internal section), `commissions` | `parties.referred_by_party_id`, `commissions`, `orders.commission_total` |
| Return / exchange / refund (cash, credit note, bank) with status | `client/order` (Return / exchange), `returns`, `credit-notes` | `orders.return_status / refund_method`, `order_items.is_restocked`, `payments`, `credit_notes` |
| Hold a bill while the customer fetches more items, serve the next one | `client/pos` (Hold F6, Held bills F7), `orders?status=draft` | `orders.status = draft`, `hold_label`, `order_no` NULL until confirm |
| Barcode scanner + generator + labels, keyboard shortcuts | every page (`?`), `pos`, `purchases`, `stock`, `product`, `barcode-labels` | `products.barcode` (unique per business) |
| Employee login with business code | `client/login`, `employees`, `business` | `businesses.business_code`, `employees` |
| Orders with delivery + billing address frozen on the order | `client/pos`, `order` ("as at order time") | `orders.party_info` (name, phone, GSTIN, billing + delivery address), `order_items` (name, HSN, unit, cost) |
| Mobile number → everything about the customer; add / edit addresses, set default | top-bar box on every client page → `client/pos?mobile=` · `customer?tab=addresses` | `parties` unique (business_id, phone), `party_addresses` |
| Currency INR default for all clients | `client/settings?tab=company` | `clients.currency_code` |
| Low-stock warning, most selling products, dashboards (all businesses + dropdown) | `client/dashboard`, `stock?tab=low`, `reports?tab=products` | `stocks.is_low_stock`, order items |
| Real cost per product and margin with an easy UI | `client/product?tab=cost` (margin calculator), `pos` (margin per line) | `purchase_items.landed_cost`, `products.cost_price`, `order_items.unit_cost` |
| Client's own SMS / email / push / gateway credentials | `client/settings?tab=integrations` | `client_integrations` (encrypted) |
| Invoice, commercial invoice, credit-note designs + all email / SMS texts in the DB; admin sets defaults with preview, client chooses / customises | `admin/templates`, `admin/template` · `client/settings?tab=templates`, `client/invoice` | `templates`, `invoices.template_id`, `credit_notes.template_id` |
| Admin portal for everything | `admin/*` (dashboard, clients, businesses, subscriptions, payments, plans, templates, notifications, cache, admins + the built pages) | — |
| Refresh keeps the same page / tab | every page: tab, filters, period, business in the URL query | Vue: `vue-router` query, never component-only state |

### Recommended SaaS flow (market standard, kept simple)
1. **Sign up** (name, email, mobile, password, optional referral code) → verify email by code or link; nothing else works before that.
2. **Onboarding wizard** (`?step=`): business details → plan. The **first business gets the free trial (length set by the super admin, 30 days by default), no card** (once per client). Every further business needs a paid plan before it opens.
3. **Plans per business**: tier (Base / Silver / Platinum) × duration (1–48 months), longer = cheaper per month (strike price shows the saving). Renewal starts at `max(now, current end)`, so early renewal loses nothing.
4. **Upgrade** mid-period: pay the new plan now; the unused value of the old one is added as extra days (no refunds, no proration maths for the client to read). Downgrade takes effect at renewal.
5. **Reminders** 7 / 3 / 1 days before expiry (email + SMS + bell, from templates). **Expired → read-only** (see data, no new orders) with a Renew button; data is never deleted for non-payment.
6. **Receipts**: every subscription payment emails a GST receipt (template `subscription_receipt`).

### How sending works with templates and client credentials
- Callers never write text: `TemplateHandler` (planned, `$this->templateHandler->render(type, event, data, clientId)`) picks the template (business choice → client copy → platform default) and fills `{{placeholders}}`; the result goes to `NotifyHandler::notifyEmail / notifySms / notifyPush` (queued by default, every message logged in `notifications`).
- Messages **to a client's customers** use that client's active `client_integrations` row for the channel; when none is active they are not sent (the client is told on the Integrations tab). Messages **to clients and admins** (OTP, verification, reminders, receipts) use the platform providers from `.env`.
- Documents (invoice, commercial invoice, credit note) render the template HTML from the order / credit-note snapshot to PDF; the row stores which `template_id` was used.

### Barcode scanning and labels
- Scanner = keyboard wedge (USB / Bluetooth HID, no driver, no plug-in): a global listener treats ≥ 6 characters typed within ~60 ms ending with Enter as a scan; on the sale screen it adds the item (qty +1 if present), on purchases / stock count / transfer it adds or counts it. Unknown code → "create product with this barcode".
- `products.barcode` is unique per business (one scan → one product). Products without one get `2` + product id (11 digits) + EAN-13 check digit — deterministic, no sequence table, and inside GS1's in-store range so it never clashes with a maker's code.
- Labels render as SVG in the browser (no library, no server PDF) and print with the browser: 50×25 mm / 38×25 mm thermal rolls or A4 sheets; fields chosen per business (name, MRP, price, batch, expiry). Thermal receipts (80 / 58 mm) print the same way.
- Fast lookups: the sale screen keeps a compact product index (id, name, barcode, SKU, price, tax, stock) in IndexedDB, refreshed by `updated_since`, so a scan resolves in < 50 ms without a request; the server re-checks price and stock on confirm.

### Held bills (park and resume)
- **Hold (F6):** saves the open bill as `orders.status = draft` with whatever is entered (customer optional, items, quantities) and an optional `hold_label`; the screen clears and focus returns to the scan box for the next customer. One keystroke, no questions.
- **Resume (F7 or a chip under the header):** lists the business's held bills (label or customer, items, amount, cashier, age) from every counter; resuming re-checks price and stock and highlights changes; then continue scanning and confirm.
- **No side effects while held:** no `order_no` (given on confirm, so numbering has no gaps), no stock reserved or moved, no ledger or commission rows. Discard = cancel the draft.
- Held bills left at day end are shown on the dashboard; the owner can discard them. The same draft status also serves quotations.

### Access: owner, partner, employees by department (decided 2026-12-07)
Fixed roles are too rigid for a shop (an accountant is neither a manager nor a cashier), so employees get a **department**: a named, editable set of areas and levels. The owner picks a department when inviting someone, and can tick or untick single areas for one person.

**Levels per area:** none (area hidden) · view · edit (daily work) · approve (edit + approvals: returns, discount over the limit, stock adjustments, cancel orders, discard held bills). Plus one **money** switch for sensitive data: cost, purchase rates, landed cost, stock value, margin, booked / realised profit, P&L, GST summary, commission, vendor dues / ledger / payments, expenses (incl. salaries).

**Areas:** Sales & held bills · Orders & returns · Customers · Products & labels · Stock · Purchases (goods receipt) · Vendors · Payments & links · Expenses · Reports · Staff · Business settings.

| Department (seeded, editable) | Sales | Orders / returns | Customers | Products | Stock | Purchases | Vendors | Payments | Expenses | Reports | Staff | Settings | Money |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| **Management** (manager) | approve | approve | edit | edit | approve | edit | view | edit | view | view | — | — | off |
| **Accounts** (accountant) | — | view | view | view | view | approve | edit | approve | approve | view | — | — | **on** |
| **Sales counter** | edit | edit | edit | view | view | — | — | edit | — | — | — | — | off |
| **Warehouse** | — | view | — | edit | approve | edit | view | — | — | — | — | — | off |

| | Owner | Partner | Employee |
|---|---|---|---|
| Who | `clients.user_id` | `employees.role = partner`, per business | `role = employee` + `department_id` (+ `permissions`) |
| Areas | all | all in their businesses | from the department |
| Money data | ✓ | ✓ | only if money is on |
| See staff and departments | ✓ | ✓ | only with Staff = view |
| Invite, change, disable / enable employees | ✓ | ✓ | only with Staff = edit, and only within their own access (never their own row) |
| Remove people, edit departments (client-wide), company settings | ✓ | — | — |
| Business profile (name, address, logo) | ✓ | ✓ | view / edit with Business settings = view / edit |
| Billing, partners, delete business / account, transfer ownership, integration keys | ✓ | — | — |

- **Enforced by the API, not the UI:** one `can(area, level)` / `canSeeMoney()` check per request from the cached access of that business; API Resources add money fields only with `canSeeMoney()`; a missing area answers 403. Vue only hides what the API already refuses.
- **No escalation:** nobody can grant an area, level or money access they do not hold; only the owner adds partners (password re-entered, audit-logged). Editing a department or a person's access, or removing a person, takes effect on their next request (cache dropped) and removal revokes all their tokens at once.
- **Goods receipt:** without money, a purchase is recorded as quantities (product, qty, batch, expiry, vendor invoice no); someone with money completes the rates, which set the landed cost.
- One person can be a partner in one business and in Warehouse in another, and work for several clients (each sign-in works in one workplace, so they stay apart).
- **Built 2026-12-09:** each client route declares its need (`workplace:<area>,<level>`, `workplace:owner`); the services scope by the signed-in workplace; `PermissionHandler::isWithin()` stops a grant above the giver's own; the Vue menu, pages and buttons follow the same rules (typed URLs too), the API stays the real check.
- The owner can also do every employee task (sell, receive goods …) — the owner is never listed in `employees`.

### Employee sign-in: workplaces (decided 2026-12-09, replaces the business-code login below)
- **Everyone** signs in with email + password (or Google / GitHub). The token pair is bound to one client (`bound_client_id`). One workplace → opened at sign-in; two or more → "Where are you working today?" (`GET /auth/workplaces`). `POST /auth/workplace` = a new token pair for the chosen client (no password; the person must own or be active staff there, else 403), the old pair deleted; other browser tabs reload. Refresh keeps the binding. Removal / disable → `revokeTokens(userId, clientId)`. One person = one login, any number of employers, never two employers' data in one session.
- The business code stays as the fixed id of a business; nobody types it at sign-in. The rest of this section is the earlier design, kept for history.
- **The code is system-generated** when a business is created: 6 characters from `ABCDEFGHJKMNPQRSTUVWXYZ23456789` (no 0/O/1/I/L, so it is easy to read out), random — not a sequence, so it gives away nothing about other businesses — checked against the unique index and regenerated on a clash. Nobody types or edits it; it stays the same for the life of the business and is never given to another business, even after deletion. Shown to the owner (copy / share button) on the business and staff pages.
- **Any business code of the same client works** (an employee in two shops of one client may type either); the session then shows every business of that client the person works in, and nothing else.

**Loophole check of the rule "every business has a system code, employees log in with it"** (all closed):
| Possible loophole | Closed by |
|---|---|
| Someone guesses codes to find businesses | One generic error for wrong code, email or password ("Those details don't match"); rate limit per IP and per code + email; 5 failures lock that email for 15 min; same response time either way. |
| The code leaks (it is printed nowhere, but staff know it) | The code is **not a secret**, only a pointer to the client; the password (and OTP if turned on) is the secret. That is why it never needs changing. |
| A removed employee still knows the code | Removal revokes all their tokens at once; their next sign-in finds no `employees` row → generic error. |
| Same email working for two clients | Same `users` row (one login per person); the code decides which client this session belongs to; the token carries that client id and every query is scoped by it. |
| Owner of client A is also an employee of client B | "I am the owner" sign-in (no code) opens only their own client; with B's code they enter B as an employee with B's access only. |
| Employee changes the business id in a request | `X-Business-Id` must be a business of the token's client **and** one the person works in, else 403 (checked in `ResolveTenant`, never trusted from the client). |
| Business deleted or subscription expired | Deleted: code retired, employees refused. Expired: employees refused for that business ("ask the owner to renew"); owner keeps read-only access and the renew page. |
| Password reset by an employee | Reset is per person (email link), not per client, and never reveals which clients the email works for. |
| Shared counter computer | Short-lived tokens (15 min, refresh on activity, `SESSION_LIFETIME` idle logout); later a cashier PIN to switch person without a full sign-in. |

### Order audit log (timeline)
Every order action is one insert-only `z_order_logs` row (`ModuleLog::record('orders', …)`): `business_id`, `order_id`, `action`, `changed_values` (old → new, money fields only for money viewers), `created_by`, IP. Written in the same `DB::transaction` as the change, so a change without its log row cannot exist.

Actions: `created` · `held` · `resumed` · `item_added` / `item_removed` / `quantity_changed` / `price_changed` · `discount_changed` (with approver when over the limit) · `customer_changed` / `address_changed` / `delivery_changed` · `confirmed` (order_no) · `payment_added` / `payment_reversed` · `link_sent` / `link_paid` · `invoice_printed` / `invoice_sent` · `return_requested` / `return_approved` / `return_received` / `refunded` / `return_rejected` · `exchanged` · `cancelled` (reason) · `commission_set` / `commission_changed` / `commission_paid` (money viewers only).

Shown as the **Timeline** tab on the order page (who, when, what changed, newest first). No edit or delete endpoint exists for it; housekeeping keeps order rows for at least 8 years (GST record rule) even when other logs are trimmed.

### Security review (target: 0 open issues)
| Risk | Rule that closes it |
|---|---|
| One client reading another's data (IDOR) | Every client query is scoped by the token's client and the checked business (`ResolveTenant`); ids in URLs are looked up inside that scope, never globally; a cross-tenant id answers 404. Feature test per module. |
| Employee seeing money data | API Resources use `$this->when($canSeeMoney, …)`; reports / exports / PDFs / CSVs go through the same check; test per Resource. |
| Privilege escalation | Nobody grants what they do not hold; partner / owner-only actions checked server-side; mass assignment blocked (`$fillable`, Form Requests). |
| Tampered totals or prices | The server recalculates every line, tax, discount and total from products and rules; client-sent totals are ignored; discount over the limit needs an approver. |
| Payment / webhook fraud | Gateway signature verified, idempotent by gateway id (unique), amount + currency + order matched before marking paid, done inside a row lock; links expire. |
| Credit note used twice | Applied inside a row lock (`lockForUpdate`), `used_amount` can never exceed `amount`, status recomputed in the same transaction. |
| Client-edited templates (XSS / template injection) | Placeholder-only renderer (`{{customer_name}}` from a fixed list, values escaped), no Blade / PHP / script evaluation; HTML cleaned by an allowlist; PDF renderer with remote fetch off (no SSRF, no AWS metadata calls). |
| Client SMTP / SMS / webhook hosts (SSRF) | Hosts resolved and refused if private, loopback, link-local or 169.254.169.254; HTTPS only; short timeouts; credentials encrypted, masked, never logged. |
| Message abuse (OTP / SMS bombing, spam) | Per-client and per-recipient rate limits on every SMS / email / push. |
| Brute force on sign-in | Generic errors, rate limits, lockout, optional OTP; audit-logged. |
| Stolen or stale sessions | 15-min access tokens, refresh rotation, idle logout, revoke-all on password change / removal / partner removal. |
| File uploads (logos, bills) | Size + MIME + extension checked, re-encoded images, stored private (S3 / disk outside web root), served by short signed URLs, random names. |
| CSV / Excel export injection | Cells starting with `= + - @` prefixed with `'`. |
| SQL injection | Eloquent / bound parameters only; sort / filter columns from an allowlist. |
| Audit tampering | Logs insert-only, no update / delete routes; retention by the housekeeping cron only. |
| GST numbering | Numbers given on confirm under a row lock, per business per FY, no gaps; cancelled documents keep their number. |
| Personal data (India DPDP Act 2023) | Collect only what a bill needs; customer data belongs to the client; export and delete-on-request for a customer; masked phones in lists for employees without customer edit; breach response steps in Doc 03. |
| Secrets and backups | Platform secrets in `.env` only; client keys encrypted with the app key; encrypted daily DB backups to a private S3 bucket (block public access, lifecycle); HTTPS + HSTS, secure cookies, strict CORS to the Vue origin. |
| Dependencies | `composer audit` and `npm audit` must be 0 before every deploy; Dependabot / weekly check. |
| Headers | CSP, X-Frame-Options DENY, nosniff, Referrer-Policy on every response. |

### Security audit (2026-12-07) — independent review, every finding closed
Four independent reviews (access & tenancy, money & transactions, content / files / infrastructure, existing code) found 46 gaps; each is closed by a rule below (built into the schema now, or a build rule a module must follow — its feature test proves it).

**Sign-in & tokens**
- Tokens only from `/api/v1/auth/login` and `/auth/workplace` (workplace binding, lockout, `is_active`, verified); the Passport password grant stays **off**, `/oauth/token` is throttled and serves refresh only through our `/auth/refresh`, which copies `bound_client_id`. *(fixed in code)*
- One failure counter per resolved user + IP shared by password, OTP, Google and email paths; progressive delay instead of a hard per-email lock; generic answers everywhere. *(admin panel fixed in code; same pattern for users)*
- OTP / Google sign in to owner mode only unless a business code is given; "if it exists, a code was sent"; sign-in by email only; the phone (unique) is never a sign-in.
- One `revokeTokens(userId, ?clientId)` revokes access **and** refresh tokens; called on removal, disable in a business, password change / reset, email change (re-verify), ownership transfer, business switched off, client suspended. `ResolveTenant` also checks those flags from the cached access map.
- Google sign-in requires `email_verified`. *(fixed in code)*

**Tenant isolation & access**
- Every id in a request **body** (credit_note_id, party / address ids, product / batch ids, department_id, reference_id …) is validated with one scoped-exists helper in the base Request (`business_id` / `client_id` of the context), never plain `exists:`.
- Departments are edited by the **owner only**; a Staff-edit employee manages only people whose access is within theirs, in businesses where they hold Staff = edit, never themselves, never `role` or partners.
- `employees.status` (invited / active / disabled) — disabling affects that business only; the client API never writes `users.*`. Invites stay pending until the person accepts while signed in; until then only the typed email is shown (no name, phone, last-active).
- The owner can never be added as an employee of their own client.
- "All businesses" aggregates include only businesses where the area and money access hold; client-level expenses (`business_id` NULL, salaries) are owner-only.
- Without money: payments lists show `received` only; party balance shown only for customer-only parties; commission never on the sale screen (money viewers set it).
- Notifications / bell filtered by the token's client; device tokens dropped on removal; money events only to money viewers.

**Money & documents**
- Payment-link webhook URL carries `client_integration_id`; signature checked with that integration's secret; link found only inside that client; under a lock: amount = link amount, INR, status `created`, not expired; more than the order's due is refused.
- Payments: order row locked, amount ≤ `grand_total − paid_amount`, `paid_amount` recomputed by SUM in the same transaction; DB CHECKs `amount > 0`, `paid_amount ≤ grand_total`; insert-only — a reversal is a new row (`reversed_payment_id`, Approve on Payments) that moves the commission back to pending. *(schema done)*
- Credit notes: same business **and** same customer, `expires_on ≥ today` (checked by date), DB CHECK `used_amount ≤ amount`; an exchange is a return credit note applied at once. *(schema done)*
- Returns: `order_items.parent_order_item_id`; parent sale locked; returned qty ≤ sold qty; refund priced from the original line's net price; cash refund ≤ paid; a refund lowers realised profit of the original sale, never counted twice. *(schema done)*
- Invoices: one per order per type (unique), `status` issued / cancelled; a confirmed order is never edited — corrections are returns / credit notes. *(schema done)*
- Numbering: `financial_year` + `sequence_no` on orders, invoices, credit notes, purchases; next = max(sequence_no) + 1 under a lock on the `businesses` row, retry once on a unique error; document date set by the server (Asia/Kolkata), backdating needs Approve. *(schema done)*
- `idempotency_key` (UUID per bill / payment from the app) unique per business on orders and payments — retries and offline sync never double a bill. *(schema done)*
- Discount limit in `businesses.settings`; any price below the product price and any delivery charge below the default counts as discount; the approver re-enters their PIN / password on the server.
- Stock: `stocks` / `product_batches` rows locked in product-id order, or a conditional `quantity >= ?` update.
- Commission editable only while `pending`; paid only when `payable` and equal to `commission_amount`; back to `pending` when the order drops below fully paid.
- Subscriptions: unique `subscription_payment_id` and `gateway_payment_id` (one payment → one period). *(schema done)*
- GST split (CGST + SGST vs IGST) from the snapshot state codes at print; delivery-charge GST at the rate of the highest-value line, decided by the server.

**Content, files, outbound calls**
- Templates use a placeholder-only renderer (`{{key}}` from a fixed list, `@if(key)`, `@items`) — never Blade / eval; a template containing `@php` is rejected (test). HTML cleaned by `symfony/html-sanitizer` (no `url()`, no `position`); copyright appended after cleaning; previews in a sandboxed iframe; URL placeholders only in `href`; system events (OTP, verify, reset) platform-only.
- PDFs: dompdf with remote loading, PHP and JS off, chroot to an empty folder; logo and UPI QR as server-made data URIs.
- Client hosts (SMTP / SMS / webhooks): resolve once, refuse private / loopback / link-local / 169.254.169.254, connect to the pinned IP, SMTP ports 25/465/587/2525 only, HTTPS only, no redirects, short timeouts, generic test errors; EC2 IMDSv2 hop limit 1. FCM token URL fixed. *(FCM + redirects fixed in code)*
- Client credentials encrypted with a separate `INTEGRATIONS_KEY` (rotation command with previous keys), masked, never logged.
- Platform SMS +91 only, per-IP and global daily caps with alert; phone OTP only after email is verified; the `log` SMS provider never works in production. *(log provider fixed in code)*
- Logo: PNG / JPG / WebP ≤ 1 MB and ≤ 4000 px before decoding, re-encoded in a job; imports ≤ 5 MB / 10k rows, queued; exports need Approve, are audited, expire in 24 h; CSV text cells starting with `= + - @ tab CR` prefixed with `'`.
- Barcodes validated `^[0-9A-Za-z-]{6,32}$`; the Vue app renders scanned / typed text only as text (never `v-html` / innerHTML); label SVG built with DOM APIs.
- Invoice links in SMS: random 32-char token route, rate-limited.

**Platform & infrastructure** *(code fixes marked)*
- Admin command runner is an **allowlist** (the app's own commands + a short list of safe Laravel ones with only their options; `admin:create` / `admin:verify` server-only). *(fixed in code)*
- Every dangerous admin action re-asks the password (cron delete / pause / bulk, job delete / retry). *(fixed in code)*
- Admin sign-in never reveals whether an email exists; the lock is per email + IP with a looser per-email cap. *(fixed in code)*
- Security headers on every response (nonce CSP on HTML, X-Frame-Options DENY, nosniff, Referrer-Policy, HSTS on HTTPS); CORS only for `FRONTEND_URLS`; trusted proxy `127.0.0.1` behind nginx with Cloudflare real IP. *(fixed in code)*
- Only the app's own exceptions choose a 4xx message; vendor errors become a generic 500. *(fixed in code)*
- Production: `SESSION_SECURE_COOKIE=true`, `LOG_LEVEL=warning`, `zend.exception_ignore_args=On`, DB and Redis on 127.0.0.1 (Redis password, alert on evictions), encrypted backups (`age`) to a private, versioned, Object-Locked bucket the VM can only write to, CI audits (0) and builds, no npm on the server, deploy via SSM (no open port 22). Details: Doc 03 §8.
- Privacy (DPDP Act 2023): super-admin views mask client customers' data and every admin read of client data is logged; an erasure job redacts a customer's personal data in notifications and audit values (GST-required fields kept); error alerts mask names.

### Speed & cost budgets (top priority)
- **Vue app:** first load < 100 KB JS gzip, each page chunk < 30 KB; no UI kit, no chart library (inline SVG); first screen < 1 s on 4G; installable PWA with cached shell; the sale screen works off cached products and queues the bill if the network drops (synced on reconnect).
- **API:** every endpoint < 2 s worst case (Doc 03), typical < 150 ms; ≤ 10 queries per request (eager loading, `preventLazyLoading` in dev); access, settings and plans from Redis; reports from indexed columns, heavy exports on the queue.
- **Boot:** `config:cache`, `route:cache`, `event:cache`, `view:cache`, OPcache + preload, composer `--no-dev --classmap-authoritative`; no package that is not used.
- **AWS cost:** one Graviton VM (t4g.small → t4g.medium) running nginx, PHP-FPM, MySQL, Redis, workers and the scheduler; the Vue build is static files served by the same nginx (or S3 + CloudFront free tier); queue = database; S3 for backups and files; no RDS / ElastiCache / SQS / load balancer / NAT until a metric demands it. Target: under ~$20 / month at launch.

### Easy for non-technical owners
- **Guided start:** after sign-up a checklist (business details → first product or CSV import → invite staff → print a test bill), each step skippable.
- **Presets, not blank forms:** four ready departments, default templates, default GST rates and units; "Reset to default" everywhere something is customised.
- **Plain words:** "Money you are owed", "What it cost you", "Profit after payments"; every setting has one line of help; no jargon like "SKU" without a hint.
- **Access editor:** a grid of areas with None / View / Edit / Approve buttons and one "Can see money" switch; a "What will they see?" preview using the view-as switch.
- **Templates:** edit text with placeholder chips and a live preview; never HTML unless they choose "Advanced".
- Large touch targets, keyboard shortcuts shown on hover, light / dark, Hindi and other languages later (all text from one language file).

### Client app (Vue.js) rules
- Separate Vue 3 + Vite app calling `/api/v1/client`; route-level lazy loading, no UI kit (the design system in `Document/design/assets/design.css` becomes its CSS), first load target < 100 KB JS gzip.
- Every piece of view state that matters on refresh lives in the URL: route + query (`?tab=`, filters, `?period=`, `?business=`); the business switcher defaults to **All businesses**.
- The top bar's customer-mobile box (shortcut `/`) is on every page and opens the sale screen for that customer.


See `02-Database-Architecture.md` for the full schema and `03-Platform-Architecture.md` for runtime, performance (2 s budget, workers), super-admin controls and notifications.
