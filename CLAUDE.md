<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.4. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain — don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If a frontend change doesn't show in the UI or you get a "Unable to locate file in Vite manifest" error, run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Use `search-docs` before changes that depend on Laravel ecosystem APIs, behavior, configuration, or version-specific syntax. Skip it for copy-only edits and other changes where package documentation is irrelevant. Reuse sufficient results already in context instead of searching again.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists, including path-scoped framework guidelines under `.ai/rules/boost`. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.
- Activate the `deploying-to-cloud` skill whenever deploying to Laravel Cloud, configuring Cloud environments or resources, using the Cloud CLI, or troubleshooting Cloud deployments.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== phpunit/core rules ===

# PHPUnit

- This project uses PHPUnit. Create tests with `php artisan make:test --phpunit {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/phpunit` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

</laravel-boost-guidelines>

# APIBackend project rules

**Tagline — fast serve, low cost.** No compromise on speed, and cheap to run on AWS: every change is judged on both — the fastest response and the smallest server / DB / Redis load (so the one-VM setup in `Document/03` §8 lasts). Every change keeps it: reusable code (one trait / handler / helper, never a copy), lowest time complexity (indexed lookups, one query instead of a loop of queries, no N+1, work in memory with keyed arrays), and the fastest response. A change that slows a hot path or duplicates logic is not merged.

**Smart DB calls — every request, job and cron.** Ask before each query: is it needed, is it already in hand, can one query do it?
- Read once, decide in memory: fetch the few rows needed in one indexed query, then filter / count / match in PHP — never re-query rows already loaded (OTP verify: 1 read + 1 write).
- Write once, atomically: the check and the change are one conditional `UPDATE … WHERE` (affected rows = the answer), not select-then-update; skip a write that has nothing to do.
- Cache what rarely changes (config, access map, plans, crons — Redis / `CachedModel`); counters and cooldowns live in Redis, not in `MAX()` / `COUNT()` queries.
- No query in a loop, no N+1 (eager-load, `whereIn`, keyed arrays); select only the columns used; every `WHERE` / `ORDER BY` of a hot path hits an index.
- Bulk work in batches with one statement each (`deleteInBatches()` helper: `DELETE … LIMIT 1000`), never select ids then delete.
- Redundant conditions are dropped when the data's own rules already guarantee them (say why in one comment).
- Pin the budget in a test: a hot path gets a query-count assertion (`DB::enableQueryLog()`), so extra calls fail the build. Details: `performance-queues` skill.

- **API only:** this app serves only APIs, for every portal — admin, client, employee, later customer. Frontends live in this same repo and call only the API: **admin panel in React** (built first), **client + employee portals in Vue.js** (built side by side), all from `Document/design/`. The Blade + Bootstrap admin panel and the old code are being deleted: no new work, fixes or DB queries in Blade — a view never queries, data comes only from the API. Admins stay in their own `admins` table; admins and users both sign in with Sanctum tokens (`HasApiTokens`).
- One route file per portal: `routes/admin.php` (`/api/v1/admin`), `routes/client.php` (`/api/v1/client`), `routes/employee.php` (`/api/v1/employee`), shared login `routes/api.php` (`/api/v1/auth`).
- Users must verify their email before any client/employee route works. One login per person: a client can also be an employee and vice versa. Everyone signs in with email + password only; each sign-in works in **one workplace** (client) at a time — `personal_access_tokens.bound_client_id`. Login opens it directly when the person has one; otherwise the app asks "where are you working today?" (`GET /auth/workplaces`); `POST /auth/workplace` swaps to a new token pair for another client without a password (old pair deleted), `client_id: null` = set up one's own business; refresh keeps it; the first business created binds the session. Switching business inside a client keeps the token. Client routes carry `workplace:setup` (unbound or own client: onboarding), `workplace` (anyone working in the client), `workplace:<area>,<level>` (that access in the URL's `{business}`, or in any business when the URL has none) `workplace:owner` (billing, departments, removals, company settings) or `workplace:partner` (the owner, or a partner of the URL's business: History tabs); services scope by the bound client, never by the owner's `user_id`; only the owner adds or changes partners, nobody changes their own row, and an employee manager gives / manages only access within their own (`PermissionHandler::isWithin`); removal / disable calls `revokeTokens(userId, clientId)` so that client's sign-ins end at once.
- Every person signs in with **email only** (no username, no phone sign-in, no phone verification). `phone` is optional contact data, unique per table. Emails are always lowercase: normalised in the request and in the model's `findUser()`.
- System-generated public codes (`users.referral_code` 10, `businesses.business_code` 10) come only from the `UniqueCode` trait (`self::lockCodes([...])` in `booted()`): random, unambiguous, never reused, never changed. Client referral only records `users.referrer_user_id` (once) — no commission or reward until a referral programme is designed.
- Branding: a client sets its business name + logo; the copyright line always comes from `SystemConfig::copyright()` (`APP_SETTINGS.brand`, admin-set), added outside every client-editable template.
- Access (`Document/01` §7 "Access"): owner (`clients.user_id`) = everything; partner (`employees.role`) = owner-level per business minus billing, partners, deleting, integration keys; employee = `departments.permissions` (areas × none / view / edit / approve + `money`) + personal `employees.permissions`; four departments seeded per client (Management, Accounts, Sales counter, Warehouse), owner-editable. The API checks `can(area, level)` / `canSeeMoney()` on every request; nobody grants more than they hold. Money data (cost, purchase rates, stock value, margin, profit, commission, vendor dues / payments, expenses) only when the controller's `$this->canSeeMoney($request, $business)` is true (the service adds the fields, never blanks them). Stock changes only through `StockService::addMovement()` (product row locked, stock + batch + ledger row + weighted-average cost in one transaction); lists page with the `PagedQueries` trait (cursor or numbered, never count(*)). Document numbers (`PUR/2026-27/0001`, `ORD/…`) only from the `NumbersDocuments` trait; the first numbered document locks `clients.fy_start_month`; party / business snapshots only from the `TakesSnapshots` trait; documents render through `$this->templateHandler` (`resolve` + `render`) and add the copyright (`config('app.copyright')`) outside the template. Commission is set by hand per order and never printed; referral is recorded only.
- `businesses.business_code` is system-generated (10 chars, no 0/O/1/I/L), never edited or reused; an identifier only, never typed at sign-in.
- Security (`Document/01` §7 "Security audit 2026-12-07" — every new module follows it): tokens only from the sign-in endpoints; the token's `bound_client_id` fixes the client; every body id is checked with the scoped-exists helper, never plain `exists:`; sign-in / reset answers never reveal whether an account exists; `revokeTokens(user, ?client)` on every removal / disable / password or email change; money writes lock the row, carry an `idempotency_key`, and payments are insert-only (reversal = new row); templates use the placeholder renderer, never Blade; outbound calls to client hosts are HTTPS, no redirects, no private IPs; panel commands are an allowlist (`CronService::ALLOWED_FRAMEWORK`, app commands, `SERVER_ONLY`); `SecurityHeaders` middleware, CORS only `FRONTEND_URLS`; only `App\` exceptions pick a 4xx message.
- Logs: one insert-only `z_<module>_logs` table per module (`z_business_logs`, `z_employee_logs`, `z_department_logs`, `z_client_logs`, `z_product_logs`, `z_party_logs`, `z_purchase_logs`, `z_order_logs` …), all through the one `ModuleLog` model (`ModuleLog::record(module, action, keys, values)`, `ModuleLog::changesOf($model)` after a save; a save that changes nothing writes no row); each module shows its own History tab (owner + partners: `workplace:partner`; billing rows owner only). Every order action writes its `z_order_logs` row in the same transaction — the order timeline. Security rules and speed / cost budgets: `Document/01` §7 — a change that breaks one is not merged.
- Super admins also verify their email (emailed link, or `php artisan admin:verify <email>` for a trusted address); admin panel = login, forgot / reset password (emailed link, Laravel password broker; admin rows keyed `admin:` + email in `password_reset_tokens`), optional Google / GitHub login (shown only when enabled + configured); no registration. Every password field in every frontend has a show / hide eye.
- Names say what they hold or do — tables, columns, variables, methods (`code_hash`, `product_batch_id`, `sendResetCode`); `z_` only on log tables, no abbreviations beyond `id`, `otp`, `gstin`, `hsn_code`, `mrp`.
- Schema: the whole database is one migration file (`0001_01_01_000000_create_database.php`: framework, then LEVEL 0 → 5); person facts only in `users` / `admins`, shop facts only in `businesses`; a device = a sign-in row in `personal_access_tokens` (no devices table); every table has `created_at`, `updated_at`, `created_by`, `updated_by` and a comment on every column. Query through Models, never `DB::table()`.
- Screenshots of tested flows go in `tests/` (one folder per area, e.g. `tests/super-admin/`).
- **Auth = Laravel Sanctum, bearer tokens only** (no cookies, no server sessions, `config/sanctum.php` `stateful` / `guard` empty). `personal_access_tokens` is polymorphic, so an admin token (`App\Models\Admin`) never passes as a user token: each portal's middleware checks the token's model. Sign-in issues an access token (15 min) + a refresh token (ability `refresh` only, `SESSION_LIFETIME` minutes); `/auth/refresh` swaps both, so idle logout = `SESSION_LIFETIME` (default 240 = 4 h) for everyone. The token row holds the device (name, type, IP, `push_token`) and `bound_client_id`; `last_used_at` is written at most once every few minutes, never on every request. No Passport, no OAuth server. Sign-in flows (`AuthService`, same code for admins and users, only the table differs): email-only login; 4 wrong passwords per email (any IP, counted in Redis, also for unknown emails) lock sign-in for 5 min → 429, each 401 says how many tries are left; every email it sends (verify link, reset link) per address: next one after 30 s, 3 sends → 5 min lock (429 + Retry-After); per-IP limits are named in `AppServiceProvider` (login 20, register / forgot / reset 10, social 20, providers 60 a minute per IP and endpoint; refresh 10 a minute per sign-in) and routes use `throttle:<name>`, never numbers; register never says an email is taken (the owner is emailed instead) and takes no phone; Google / GitHub need the encrypted `state` from the redirect endpoint (the frontend also compares it) and drop a password set before the email was proven; `logout` = this device, `logout-all` = every device; expired tokens pruned daily (`sanctum:prune-expired`).
- Settings: `SystemConfig::setting()` (DB, cached), exactly the rows `SystemConfigSeeder` defines — the admin edits values, never adds or deletes a row (no `is_system` flag): `APP_SETTINGS` (maintenance, error_alert, retention, fcm, sms, brand) and `LOGIN` (google, github, otp) — new settings join one of them as a section before a new key is considered; secrets only in `.env`, read through `config/services.php`. Queue jobs (live + failed) are managed at Admin → Queue jobs; API down / up at Admin → Maintenance (`CheckMaintenance`, admin API never blocked).
- Audit: every admin write action and sign-in attempt calls `ApplicationLog::record(module, action, recordId, values)` (`z_application_logs`; secrets never logged); viewed at Admin → Audit log. A new admin module adds its name to `ApplicationLog::ADMIN_MODULES`.
- Dangerous admin actions carry the `ConfirmAdminPassword` middleware (password re-entered within 15 min). Old logs are deleted by the daily `app:housekeeping` cron (`APP_SETTINGS.retention`) through the `deleteInBatches()` helper (one `DELETE … LIMIT 1000` per batch on an indexed date) — never select-then-delete.
- Handlers (`app/Handlers/`): reusable cross-module functionality called from anywhere — `PermissionHandler` (`forClient(user, clientId)` → business_id ⇒ role / areas / money, cached per user per client; `can(access, area, level)`, `canSeeMoney(access)`; every departments / employees / business change calls `forgetClient(clientId)`), `NotifyHandler` (every email / SMS / push, logged in `notifications`). Common functionality goes in a Handler, not copied between modules. Use them as `$this->permissionHandler`, `$this->paymentGatewayHandler` (client's own Razorpay: payment links, key test, webhook signature), `$this->notifyHandler` (`notifyEmail` / `notifySms` / `notifyPush` / `notifyAdmins`: queued by default, every message logged in `notifications` queued → sent / failed, `secret:` masks an OTP; non-production mail goes only to `MAIL_TEST_TO`) and `$this->systemConfig` (`setting` / `getValue` / `setValue`) through the `App\Traits\UsesHandlers` trait (PHP 8.4 read-only property hooks; in every controller via the base `Controller`, add `use UsesHandlers;` to a service, handler or middleware); never import or `app()` a handler there. Only static code (models, `routes/console.php`) uses `app(XHandler::class)`. A new handler gets one property in the trait.
- Crons and one-off commands are managed from the admin panel (`cron_masters`, `cron_logs`, `CronService`); never run shell commands from the app.
- Frontends (React admin, Vue client / employee): clean light + dark theme (toggle, remembered per browser, follows the system on first visit); notification bell with unread count; only the code in use is bundled, per-page code split; heavy JS (Firebase) is lazy-loaded. **Lightweight and fast is the top priority.**
- Every plan, design doc, artifact or generated file goes in `Document/` — nowhere else (Claude skills stay in `.claude/skills/`).
- Plan: `Document/01-Project-Plan.md`. Schema: `Document/02-Database-Architecture.md` — update it with every migration.
- Folders per portal: a controller / service / request used by one portal lives in its `Admin/`, `Client/` (later `Employee/`) folder, without the portal in its name (`Client\SettingService`); one used by several portals stays at the root (`AuthService`, `PlanService`, `AuditLogService`) and is imported where needed. Models, Handlers and Traits are shared and stay flat. `BaseService` holds only helpers every service needs.
- Architecture follows `CPBackend/V3Backend`, module-based: one Controller, Service (`extends BaseService`), Request per module — no Repository / Contract: queries live in the Service (every WHERE through `$this->applyFilters($builder, [...])`, never a `->where()` chain — rule and exceptions in the `module-architecture` skill; column names only from code) or on the Model — and **as few classes as possible** beyond that (see `module-architecture` skill). Skills: `module-architecture`, `database-schema`, `system-config-redis`, `payment-gateway`, `performance-queues`, `notifications`.
- Runtime, 2-second budget, workers, super-admin controls, notifications: `Document/03-Platform-Architecture.md`.
- Small, rarely changed tables (`system_configs`, `cron_masters`, `plans`) use the `App\Traits\CachedModel` trait: `Model::cached()` returns real models from Redis (key `model:{table}:all`, built once per request), dropped on every model save / delete; call `Model::flushCache()` after a query-builder mass update. Never hand-roll another cache for such a table.
- Hosting (`Document/03` §8): cheap and the same on local / AWS / GCP — one VM runs web, DB, Redis, Supervisor workers and the scheduler; queue = database; no paid managed service (RDS, ElastiCache, SQS, load balancer, NAT) until a metric demands it. Worker counts and queue lists are server config only; panel runs use the `long` queue.
- MySQL 8 **or PostgreSQL** (portable migrations and queries; `CaseInsensitiveQueryBuilder` on pgsql) + Redis; config in the `system_configs` table, cached in Redis; secrets only in `.env`.
- Keep parameters minimal: no column or table a current feature does not need.
- Templates: every invoice / commercial invoice / credit-note design, email and SMS / push text lives in the `templates` table (platform defaults by the super admin with preview, client copies) — never hard-coded in PHP or Blade. A client's own SMS / email / push / gateway credentials live encrypted in `client_integrations`, masked in responses, never logged; never deleted, only switched off (`is_active`).
- Page designs: `Document/design/` (open `index.html`); build the Vue client pages and new admin pages from them. Client app keeps every refresh-relevant state (tab, filters, period, business) in the URL query.
