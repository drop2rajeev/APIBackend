---
name: module-architecture
description: Use when creating or changing any API module in APIBackend (controller, service, repository, request, resource, route, middleware, tenant scoping). Defines the V3Backend-style module-based layering, one class per module per layer, response format and tenant rules.
---

# Module architecture (V3Backend pattern, module-based)

Full plan: `Document/01-Project-Plan.md`. Schema: `Document/02-Database-Architecture.md`.

## One module = exactly these classes
| Layer | Class | Location |
|---|---|---|
| Route | entries in `routes/admin.php` / `routes/client.php` / `routes/webhooks.php` | included by `routes/api.php` |
| Request | `{Module}Request` (one per module) | `app/Http/Requests/` |
| Filter request (lists only) | `{Module}FilterRequest` | `app/Http/Requests/Filters/` |
| Controller | `{Module}Controller` | `app/Http/Controllers/API/V1/{Admin|Client}/` |
| Service | `{Module}Service extends BaseService` | `app/Services/` |
| Repository | `{Module}Repository extends BaseRepository implements {Module}RepositoryContract` | `app/Repositories/`, `app/Contracts/` |
| Resource | `{Module}Resource` (+ `{Child}Resource`) | `app/Http/Resources/{Module}/` |

**Module-based repository:** the module's repository queries **every table the module owns** (`PurchaseRepository` handles `purchases` and `purchase_items`). Never create a repository per table. The module → tables map is in the plan, section 4.

## Layer rules
- **Request:** split rules into methods per action (`storeRules()`, `updateRules()`, `receiveRules()`); `rules()` picks by route action. No new Request class per endpoint.
- **Controller:** thin — validated data → one service call → `ApiResponses` helper. `try/catch`, map `$e->getCode()` (400/401/402/403/404/422/429) else 500. No queries, no business logic.
- **Service:** all business logic; multi-table writes in `DB::transaction()`; clears its Redis keys after a write. `DB::` in a service is only `DB::transaction()`.
- **Repository:** all Eloquent queries; every public method declared on its Contract; bind Contract → Repository in a service provider. No `DB::table()`.
- **Cross-module:** a service calls another module's **service**, never its repository (`PurchaseService` → `StockService::addMovement()`).
- **Batch callers:** methods reused in loops take `int|Model` and `loadMissing()`; never query per row.

## Tenancy
- Tenant tables carry `client_id`, `business_id`, `created_by`.
- Tenant models use the `BelongsToTenant` trait: global scope from `TenantContext` + auto-fill of `client_id`, `business_id`, `created_by` on create. The scope fails closed: no tenant context → exception.
- `ResolveTenant`: the client is the token's bound client (`personal_access_tokens.bound_client_id`; NULL = owner mode of the user's own client); `X-Business-Id` must be a business of that client the person works in, else 403. Owner (`clients.owner_user_id`) = all businesses of their client; partner / employee = rows in `business_users` (`role = partner | employee`). One user can be both.
- Access: no fixed manager / staff roles and no role middleware. Check `can(area, level)` / `canSeeMoney()` from the access map (owner, partner, or `departments.permissions` + personal `business_users.permissions`), cached per user per client in `user:{id}:client:{client_id}:access`; any departments / business_users / business change bumps the client's version key, dropping it.
- Queued jobs carry `client_id`, business ids and `canSeeMoney` and restore the tenant context themselves.
- Every portal is an API (admin included); the Blade admin panel is a temporary consumer. Portals = route files: `routes/admin.php` (temporary Blade panel, session guard `admin`, `/admin/*`; admin APIs go under `/api/v1/admin`), `routes/client.php` (`/api/v1/client/*`), `routes/employee.php` (`/api/v1/employee/*`), shared login in `routes/api.php` (`/api/v1/auth/*`). Client + employee groups carry `auth:api` + `verified`.
- Super-admin code calls `withoutTenant()` explicitly; never a bare `withoutGlobalScope`.
- `EnsureSubscriptionActive` (per business): expired → employees refused for that business, owner read-only with the renew page.

## Responses (`App\Traits\ApiResponses`, port of V3)
`{ "message": "...", "data": ..., "meta"?: {per_page,count,total,current_page,total_pages} }`; errors `{ message, data: {}, errors }`; empty list → `"No Record Found"`.

## Fewest classes possible (user rule)
- Before creating a class, put the code in the class that already owns the concern. A new class only when it is a genuinely separate module, a framework-required type (Model, Request, Resource, Migration), or the user asks.
- Sensitive fields (cost, purchase rates, stock value, margin, profit, commission, vendor money, expenses) go only to the owner, that business's partners and employees whose department has money on: the Resource adds them with `$this->when($canSeeMoney, ...)`, areas are checked with `can(area, level)` and owner-only endpoints answer 403 to everyone else — never rely on the Vue app hiding them (list: `Document/01-Project-Plan.md` §7).
- No class whose only job is to be called by one other class (no single-use Service, Job, Contract, Channel, DTO, Action): use a method, a private method, or a queued `static fn` closure instead.
- A Contract exists only for a module Repository (DI binding) or when 2+ real implementations already exist. Variants (alert platforms, providers) start as methods behind a `match`; extract classes only when they grow past a screen.
- One file per concern: responses = `App\Traits\ApiResponses` only; errors + alerts = `App\Exceptions\ExceptionHandler` only.
- Handlers (`app/Handlers/{Name}Handler`): reusable functionality many modules call directly (`OtpHandler`, `SmsHandler`, `NotificationHandler`); its variants are constants on the handler (e.g. `OtpHandler::TYPES`) and anything else is refused. Shared logic goes into a Handler instead of being copied. Handlers are `#[Singleton]` and stateless (Octane-safe). Use them as `$this->otpHandler`, `$this->smsHandler`, `$this->notificationHandler` (`notifyEmail` / `notifySms` / `notifyPush` / `notifyAdmins`) and `$this->systemConfig` (`setting` / `getValue` / `setValue`) through the `App\Traits\UsesHandlers` trait (PHP 8.4 read-only property hooks; in every controller via the base `Controller`, add `use UsesHandlers;` to a service, handler or middleware); constants as `$this->otpHandler::TYPE_ADMIN_LOGIN` — never import or `app()` a handler there. Only static code (models, `routes/console.php`) uses `app(XHandler::class)`. A new handler gets one property in the trait.

## Errors (app/Exceptions/ExceptionHandler.php — rendering, reporting and alerts in one class)
- A user-facing failure: `throw new Exception('Message', 4xx)` (400/402/403/404/409/422) — the code becomes the HTTP status. Field errors: `throw new CustomValidationException(['field' => 'Message'])`.
- Controllers `catch (Throwable $e)` → `return $this->respondException($e, 'Fallback 5xx message');` — it reports system faults and answers exactly like an uncaught exception.
- Never log + alert by hand: a caught exception you do not rethrow goes through `report($e)` (log + Google Chat alert for 5xx only).
- DB payload errors (duplicate, FK, not-null, too long …) map to 409/422 via `ExceptionHandler::MYSQL_CLIENT_ERRORS` (MySQL driver code) and `PGSQL_CLIENT_ERRORS` (pgsql SQLSTATE); everything else is 500 + alert.
- New alert platform (Slack, Teams …): one `send{Platform}()` method + one `match` arm in `ExceptionHandler::deliverAlert()` + its webhook under `error_alert.platforms` in `config/services.php`.

## Code style
- `declare(strict_types=1);`, `final` classes, explicit return types.
- Docblock: `@author` + single-line `@purpose`. One-line comments only, and only for a non-obvious why.
- Prefixed primary keys (`order_id`) — set `$primaryKey` on every model.
- Files: upload via a helper to private storage with a random name, store the **path** in the DB, never a URL (serving rules: `Document/03` §8.6).

## Checklist for a new module
1. Migration(s) per `database-schema` skill.
2. Model(s) with `$primaryKey`, `$fillable`, casts, `BelongsToTenant` if tenant data.
3. Contract + Repository (+ binding).
4. Service.
5. Request, Controller, Resource, routes.
6. Redis keys + invalidation per `system-config-redis` skill.
7. Feature test for the happy path and the tenant-isolation path (another business's id → 403/404).
