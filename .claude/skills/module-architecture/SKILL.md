---
name: module-architecture
description: Use when creating or changing any API module in APIBackend (controller, service, request, resource, route, middleware, tenant scoping). Defines the V3Backend-style module-based layering, one class per module per layer, response format and tenant rules.
---

# Module architecture (V3Backend pattern, module-based)

Full plan: `Document/01-Project-Plan.md`. Schema: `Document/02-Database-Architecture.md`.

## One module = exactly these classes
| Layer | Class | Location |
|---|---|---|
| Route | entries in `routes/admin.php` / `routes/client.php` / `routes/webhooks.php` | included by `routes/api.php` |
| Request | `{Module}Request` (one per module) | `app/Http/Requests/{Admin|Client|Employee}/`; root only when shared |
| Filter request (lists only) | `{Module}FilterRequest` | `app/Http/Requests/Filters/` |
| Controller | `{Module}Controller` | `app/Http/Controllers/API/V1/{Admin|Client|Employee}/`; root only when shared (`AuthController`) |
| Service | `{Module}Service extends BaseService` | `app/Services/{Admin|Client|Employee}/` when one portal uses it; `app/Services/` root when more than one does (`AuthService`, `PlanService`, `AuditLogService`), imported by each portal's controller / service |
| Resource | `{Module}Resource` (+ `{Child}Resource`) | `app/Http/Resources/{Module}/` |

**Routes:** one full line per endpoint — `Route::get('settings', [V1\Client\SettingController::class, 'show'])->name('settings.show');` with its `whereNumber` and name; never `Route::prefix(...)->controller(...)->group(...)` with bare method names. Only the version / portal prefix and middleware groups wrap them.

**No repository layer:** the module's Service queries every table the module owns (through its Models). A query reused across modules becomes a small static method or scope on its Model.

**Filters = `$this->applyFilters($builder, [...])`, always.** Every WHERE in a Service goes through `BaseService::applyFilters()`, one array per query, never a chain of `->where()` calls:
- `'column' => value` (=), `'column >' => now()` (any operator after a space), `'column' => [1, 2]` (IN), `'column' => null` (IS NULL), `'column !=' => null` / `[…]` (NOT NULL / NOT IN); the primary key by its column name (`'employee_id' => $id`, `'admin_id !=' => …`) instead of `whereKey()` / `whereKeyNot()`; an optional condition is spread in (`...($id ? ['department_id !=' => $id] : [])`).
- Keys (column names) are written in code, never taken from the request.
- Not covered, so written by hand: an OR group (`->where(fn …)`), a relation query (`$person->tokens()->where(…)`), a filter on a `Collection` (`Model::cached()->where(…)`), `findOrFail($id)`, and Handlers / Models (they do not extend `BaseService`).

## Layer rules
- **Request:** split rules into methods per action (`storeRules()`, `updateRules()`, `receiveRules()`); `rules()` picks by route action. No new Request class per endpoint.
- **Controller:** thin — validated data → one service call → `ApiResponses` helper. `try/catch`, map `$e->getCode()` (400/401/402/403/404/422/429) else 500. No queries, no business logic.
- **Service:** all business logic; multi-table writes in `DB::transaction()`; clears its Redis keys after a write. `DB::` in a service is only `DB::transaction()`.
- **Queries:** Eloquent only, in the Service or on the Model; no `DB::table()`.
- **Cross-module:** a service calls another module's **service**, never its models' tables directly (`PurchaseService` → `StockService::addMovement()`).
- **Batch callers:** methods reused in loops take `int|Model` and `loadMissing()`; never query per row.

## Tenancy
- Tenant tables carry `client_id`, `business_id`, `created_by`.
- Tenant models use the `BelongsToTenant` trait: global scope from `TenantContext` + auto-fill of `client_id`, `business_id`, `created_by` on create. The scope fails closed: no tenant context → exception.
- `workplace` middleware (`EnsureWorkplace`): the client is the token's `personal_access_tokens.bound_client_id` (NULL = not chosen: only `workplace:setup` routes); it sets the request attributes `client_id` and `access` (from `PermissionHandler::forClient`, cached); a business id must be in that access map, else 403/404. Routes declare the access they need: `->middleware('workplace:staff,edit')` (area, level of `Department::AREAS` × `LEVELS`), `workplace:owner`, `workplace:partner` (owner or a partner of the URL's business — History tabs), `workplace:setup`, or plain `workplace`; services then scope by `$this->workplaceClientId()`. Owner (`clients.user_id`) = all businesses of their client; partner / employee = rows in `employees` (`role = partner | employee`). One user can be both.
- Access: no fixed manager / staff roles and no role middleware. Check `can(area, level)` / `canSeeMoney()` from the access map (owner, partner, or `departments.permissions` + personal `employees.permissions`), cached per user per client in `user:{id}:client:{client_id}:access`; any departments / employees / business change bumps the client's version key, dropping it.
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
- A Contract exists only when 2+ real implementations already exist. Variants (alert platforms, providers) start as methods behind a `match`; extract classes only when they grow past a screen.
- One file per concern: responses = `App\Traits\ApiResponses` only; errors + alerts = `App\Exceptions\ExceptionHandler` only.
- Handlers (`app/Handlers/{Name}Handler`): reusable functionality many modules call directly (`PermissionHandler`, `NotifyHandler`); its variants are constants on the handler and anything else is refused. Shared logic goes into a Handler instead of being copied. Handlers are `#[Singleton]` and stateless (Octane-safe). Use them as `$this->permissionHandler`, `$this->notifyHandler` (`notifyEmail` / `notifySms` / `notifyPush` / `notifyAdmins`) and `$this->systemConfig` (`setting` / `getValue` / `setValue`) through the `App\Traits\UsesHandlers` trait (PHP 8.4 read-only property hooks; in every controller via the base `Controller`, add `use UsesHandlers;` to a service, handler or middleware); never import or `app()` a handler there. Only static code (models, `routes/console.php`) uses `app(XHandler::class)`. A new handler gets one property in the trait.

## Errors (app/Exceptions/ExceptionHandler.php — rendering, reporting and alerts in one class)
- A user-facing failure: `throw new ApiException('Message', 4xx)` (400/403/404/409/422/429, optional headers such as Retry-After) — only `App\Exceptions\ApiException` picks the HTTP status; any other exception answers 500. Field errors: `throw new CustomValidationException(['field' => 'Message'])`.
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
3. Service (`extends BaseService`), with the module's queries.
4. (no repository)
5. Request, Controller, Resource, routes.
6. Redis keys + invalidation per `system-config-redis` skill.
7. Feature test for the happy path and the tenant-isolation path (another business's id → 403/404).
