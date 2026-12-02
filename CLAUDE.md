<laravel-boost-guidelines>
# Laravel Application

This repository contains a Laravel application. Complete the following setup before working on the user's request.

## Prerequisites

Verify that PHP and Composer are available:

```sh
php -v
composer -V
```

If either command is unavailable, detect the user's operating system and install the prerequisites with the appropriate command:

macOS:

```sh
/bin/bash -c "$(curl -fsSL https://php.new/install/mac/8.5)"
```

Windows PowerShell:

```powershell
Set-ExecutionPolicy Bypass -Scope Process -Force; [System.Net.ServicePointManager]::SecurityProtocol = [System.Net.ServicePointManager]::SecurityProtocol -bor 3072; iex ((New-Object System.Net.WebClient).DownloadString('https://php.new/install/windows/8.5'))
```

Linux:

```sh
/bin/bash -c "$(curl -fsSL https://php.new/install/linux/8.5)"
```

After installation, ask the user to restart their terminal. If the agent needs the restarted shell to continue, ask the user to reopen their terminal and rerun their original prompt.

## Agent Setup

Install Laravel Boost from the application root before making application changes:

```sh
composer require laravel/boost --dev
php artisan boost:install
```

Boost replaces these bootstrap instructions with guidelines tailored to the application. After installation, read `AGENTS.md` again and continue with the user's original request using the generated guidelines.
</laravel-boost-guidelines>

# APIBackend project rules

- Client and employee portals are **REST APIs** for the separate Vue.js app; the **super admin panel is server-rendered Blade + Bootstrap** (session guard `admin`, `admins` table).
- One route file per portal: `routes/admin.php` (`/admin`), `routes/client.php` (`/api/v1/client`), `routes/employee.php` (`/api/v1/employee`), shared login `routes/api.php` (`/api/v1/auth`).
- Users must verify their email before any client/employee route works. One login per person: a client can also be an employee and vice versa.
- Super admins also verify their email (emailed link, or `php artisan admin:verify <email>` for a trusted address); admin panel = login, forgot / reset password, optional Google / GitHub login (shown only when enabled + configured); no registration. Every password field gets the show / hide eye from `resources/js/admin.js`.
- Schema: one migration file in hierarchy order; every table has `created_at`, `updated_at`, `created_by`, `updated_by` and a comment on every column. Query through Models, never `DB::table()`.
- Screenshots of tested flows go in `Document/test/` (one folder per area, e.g. `Document/test/super-admin/`).
- Idle logout = `SESSION_LIFETIME` (minutes, default 120 = 2 h) for everyone: admin session slides on each request; user Passport access tokens last 15 min and refresh tokens `SESSION_LIFETIME` (renewed on every refresh) — set in `AppServiceProvider::boot()`.
- Crons and one-off commands are managed from the admin panel (`crons`, `cron_logs`, `CronService`); never run shell commands from the app.
- Admin UI: clean light + dark theme (toggle, remembered per browser, follows the system on first visit); notification bell with unread count; only the Bootstrap parts in use are bundled; heavy JS (Firebase) is lazy-loaded. **Lightweight and fast is the top priority.**
- Every plan, design doc, artifact or generated file goes in `Document/` — nowhere else (Claude skills stay in `.claude/skills/`).
- Plan: `Document/01-Project-Plan.md`. Schema: `Document/02-Database-Architecture.md` — update it with every migration.
- Architecture follows `CPBackend/V3Backend`, module-based: one Controller, Service, Request, Repository (+ Contract) per module — and **as few classes as possible** beyond that (see `module-architecture` skill). Skills: `module-architecture`, `database-schema`, `system-config-redis`, `payment-gateway`, `performance-queues`, `notifications`.
- Runtime, 2-second budget, workers, super-admin controls, notifications: `Document/03-Platform-Architecture.md`.
- MySQL 8 **or PostgreSQL** (portable migrations and queries; `CaseInsensitiveQueryBuilder` on pgsql) + Redis; config in the `system_configs` table, cached in Redis; secrets only in `.env`.
- Keep parameters minimal: no column or table a current feature does not need.
