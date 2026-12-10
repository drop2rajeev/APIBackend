<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The whole database in one file, read top to bottom: framework tables, then LEVEL 0 → 5. */
return new class extends Migration
{
    public function up(): void
    {
        // Who created / last changed the row; 1 = the System account (ApplicationDataSeeder::defaultAdminAndUser()) for sign-up, jobs, seeders and the console.
        $audit = static function (Blueprint $table, string $who = 'users.user_id'): void {
            $table->unsignedBigInteger('created_by')->default(1)->comment("{$who} who created the row; 1 = the System account (no FK)");
            $table->unsignedBigInteger('updated_by')->default(1)->comment("{$who} who last changed the row; 1 = the System account (no FK)");
        };

        // ── Framework ──────────────────────────────────────────────────────────

        Schema::create('cache', function (Blueprint $table) {
            $table->comment('Cache store when CACHE_STORE=database (Redis in production)');
            $table->string('key')->primary()->comment('Cache key');
            $table->mediumText('value')->comment('Serialised value');
            $table->bigInteger('expiration')->index()->comment('Unix time it expires');
        });

        Schema::create('cache_locks', function (Blueprint $table) {
            $table->comment('Atomic locks of the database cache store');
            $table->string('key')->primary()->comment('Lock name');
            $table->string('owner')->comment('Random owner token of the holder');
            $table->bigInteger('expiration')->index()->comment('Unix time the lock frees itself');
        });

        Schema::create('jobs', function (Blueprint $table) {
            $table->comment('Database queue: jobs waiting for a worker');
            $table->id()->comment('Primary key');
            $table->string('queue')->index()->comment('Queue name: default, notifications, long ...');
            $table->longText('payload')->comment('Serialised job');
            $table->unsignedSmallInteger('attempts')->comment('Tries so far');
            $table->unsignedInteger('reserved_at')->nullable()->comment('Unix time a worker took it; NULL = waiting');
            $table->unsignedInteger('available_at')->comment('Unix time it may run');
            $table->unsignedInteger('created_at')->comment('Unix time it was queued');
        });

        Schema::create('failed_jobs', function (Blueprint $table) {
            $table->comment('Jobs that failed every try');
            $table->id()->comment('Primary key');
            $table->string('uuid')->unique()->comment('Job UUID');
            $table->text('connection')->comment('Queue connection');
            $table->text('queue')->comment('Queue name');
            $table->longText('payload')->comment('Serialised job');
            $table->longText('exception')->comment('Exception with stack trace');
            $table->dateTime('failed_at')->useCurrent()->index()->comment('When it failed for the last time');
        });

        // ── LEVEL 0 · Platform ─────────────────────────────────────────────────

        Schema::create('admins', function (Blueprint $table) use ($audit) {
            $table->comment('Super admins of the admin panel; created only from the console (no registration)');
            $table->id('admin_id')->comment('Primary key');
            $table->string('name', 100)->comment('Full name');
            $table->string('email', 150)->unique()->comment('Sign-in email, always lowercase');
            $table->string('phone', 16)->nullable()->unique()->comment('Mobile with country code, digits and an optional +; contact only, never a sign-in');
            $table->dateTime('email_verified_at')->nullable()->comment('When the email was verified');
            $table->string('password')->comment('Hashed password');
            $table->boolean('is_active')->default(true)->comment('false = cannot sign in');
            $table->dateTime('created_at')->nullable()->comment('When the row was created');
            $table->dateTime('updated_at')->nullable()->comment('When the row was last changed');
            $audit($table, 'admins.admin_id');
        });

        Schema::create('currencies', function (Blueprint $table) use ($audit) {
            $table->comment('Currencies a client can work in; master data, read from the cache');
            $table->id('currency_id')->comment('Primary key');
            $table->char('currency_code', 3)->unique()->comment('ISO 4217 code, e.g. INR');
            $table->string('name', 50)->comment('Currency name, e.g. Indian Rupee');
            $table->string('symbol', 5)->comment('Symbol shown next to amounts, e.g. ₹');
            $table->boolean('is_active')->default(true)->comment('false = cannot be chosen for a new client');
            $table->dateTime('created_at')->nullable()->comment('When the row was created');
            $table->dateTime('updated_at')->nullable()->comment('When the row was last changed');
            $audit($table, 'admins.admin_id');
        });

        Schema::create('countries', function (Blueprint $table) use ($audit) {
            $table->comment('Countries for addresses; master data, read from the cache');
            $table->id('country_id')->comment('Primary key');
            $table->char('country_code', 2)->unique()->comment('ISO 3166-1 alpha-2 code, e.g. IN');
            $table->string('name', 100)->comment('Country name, e.g. India');
            $table->string('phone_code', 5)->comment('International dialling code, e.g. +91');
            $table->boolean('is_active')->default(true)->comment('false = cannot be chosen for a new address');
            $table->dateTime('created_at')->nullable()->comment('When the row was created');
            $table->dateTime('updated_at')->nullable()->comment('When the row was last changed');
            $audit($table, 'admins.admin_id');
        });

        Schema::create('plans', function (Blueprint $table) use ($audit) {
            $table->comment('Plans & prices, bought per business: one row = tier + duration + price (INR); exactly one row is the free trial (is_trial)');
            $table->id('plan_id')->comment('Primary key');
            $table->string('plan_name', 50)->comment('Tier name: Base, Silver, Platinum, Free trial');
            $table->unsignedSmallInteger('duration_count')->comment('Validity: months for a paid plan (1, 3, 6, 12, 24, 48), days for the trial (7, 15, 30, 365 ...)');
            $table->enum('duration_unit', ['day', 'month'])->comment('Unit of duration_count: day (trial) or month (paid plans)');
            $table->decimal('price', 12, 2)->comment('Price in INR; 0 for the trial');
            $table->decimal('strike_price', 12, 2)->nullable()->comment('Crossed-out original price shown next to the price');
            $table->unsignedSmallInteger('max_users')->nullable()->comment('Staff allowed in the business; NULL = unlimited');
            $table->unsignedSmallInteger('max_warehouses')->nullable()->comment('Warehouses allowed in the business; NULL = unlimited');
            $table->jsonb('features')->nullable()->comment('Any other limit / switch, e.g. {"sms_per_month": 500}');
            $table->boolean('is_trial')->default(false)->comment('true = the one free-trial plan (seeded, never deleted or duplicated); its days apply to new trials only');
            $table->boolean('is_active')->default(true)->comment('false = not sold; the trial row off = no free trial');
            $table->unsignedTinyInteger('sort_order')->default(0)->comment('Display order on the pricing page');
            $table->dateTime('created_at')->nullable()->comment('When the row was created');
            $table->dateTime('updated_at')->nullable()->comment('When the row was last changed');
            $table->softDeletesDatetime()->comment('Soft delete by the admin: hidden from the panel and buyers, kept for the subscriptions that bought it');
            $audit($table, 'admins.admin_id');
            // Includes deleted rows: adding a deleted tier + duration again restores that row.
            $table->unique(['plan_name', 'duration_count', 'duration_unit']);
            $table->index(['is_active', 'sort_order']);
        });

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->comment('Pending password-reset links (Laravel password broker), one per person; admins are keyed "admin:" + email so both share this table');
            $table->string('email')->primary()->comment('User email, or "admin:" + admin email');
            $table->string('token')->comment('Hashed reset token');
            $table->dateTime('created_at')->nullable()->comment('When the link was sent; it expires after auth.passwords.*.expire minutes');
        });

        // ── LEVEL 1 · People and API sign-ins ──────────────────────────────────

        Schema::create('users', function (Blueprint $table) use ($audit) {
            $table->comment('Every person who signs in to the client / employee portals');
            $table->id('user_id')->comment('Primary key');
            $table->string('name', 100)->comment('Full name');
            $table->string('email', 150)->unique()->comment('Sign-in email, always lowercase');
            $table->string('phone', 16)->nullable()->unique()->comment('Mobile with country code, digits and an optional +; contact only, never a sign-in');
            $table->dateTime('email_verified_at')->nullable()->comment('When the email was verified; portal routes refuse access while NULL');
            $table->string('password')->nullable()->comment('Hashed password; NULL for an account made by Google / GitHub sign-up until a password is set');
            $table->date('date_of_birth')->nullable()->comment('Date of birth');
            $table->date('anniversary')->nullable()->comment('Wedding anniversary');
            $table->enum('gender', ['male', 'female', 'other'])->nullable()->comment('Gender');
            $table->dateTime('created_at')->nullable()->comment('When the row was created');
            $table->dateTime('updated_at')->nullable()->comment('When the row was last changed');
            $audit($table);
        });

        Schema::create('personal_access_tokens', function (Blueprint $table) {
            $table->comment('Sanctum API sign-ins of users and admins, one row per token, with the device and its push token; there is no devices table');
            $table->id()->comment('Primary key');
            $table->string('tokenable_type')->comment('Model that signed in: App\\Models\\User or App\\Models\\Admin');
            $table->unsignedBigInteger('tokenable_id')->comment('Primary key of that user / admin');
            $table->string('name', 36)->index()->comment('Sign-in session id (UUID) shared by its access and refresh token');
            $table->string('token', 64)->unique()->comment('SHA-256 hash of the token');
            $table->text('abilities')->nullable()->comment('JSON list: ["admin"] / ["user"] = access token, ["admin-refresh"] / ["user-refresh"] = refresh token');
            $table->string('device_id', 191)->nullable()->index()->comment('Id the app gives its device, so a new sign-in on it replaces the old one');
            $table->enum('device_type', ['android', 'ios', 'web'])->nullable()->comment('Kind of device');
            $table->string('device_name', 100)->nullable()->comment('Phone / browser name, shown in signed-in devices');
            $table->string('push_token')->nullable()->index()->comment('FCM token of this device; push goes to the person\'s live sign-ins');
            $table->unsignedBigInteger('bound_client_id')->nullable()->index()->comment('clients.client_id this sign-in works in (owner, partner or employee); NULL = not chosen yet, only setup routes work; no FK, the table is created before clients');
            $table->dateTime('last_used_at')->nullable()->comment('Last request made with it');
            $table->dateTime('expires_at')->nullable()->index()->comment('Token stops working after this');
            $table->dateTime('created_at')->nullable()->comment('When the person signed in');
            $table->dateTime('updated_at')->nullable()->comment('When the row last changed');
            $table->index(['tokenable_type', 'tokenable_id']);
        });

        // ── LEVEL 1 · Client ───────────────────────────────────────────────────

        Schema::create('clients', function (Blueprint $table) use ($audit) {
            $table->comment('The paying account (tenant) of one owner: account settings only; names, GST and addresses live on users and businesses');
            $table->id('client_id')->comment('Primary key');
            $table->unsignedBigInteger('user_id')->unique()->comment('users.user_id of the owner; unique, so one account per person (stops repeated free trials)');
            $table->unsignedBigInteger('currency_id')->index()->comment('currencies.currency_id every amount of this client is in; INR today');
            $table->unsignedTinyInteger('fy_start_month')->default(4)->comment('Month the financial year starts (1-12, on the 1st); 4 = 1 April - 31 March; locked after the first numbered document');
            $table->enum('status', ['active', 'suspended'])->default('active')->comment('suspended = blocked by the super admin');
            $table->boolean('trial_used')->default(false)->comment('true once the one free trial has been given (first business)');
            $table->jsonb('meta')->comment('Snapshot data read without joins: {"currency": {currency_id, currency_code, name, symbol}}; rewritten with currency_id; room for later keys');
            $table->dateTime('created_at')->nullable()->comment('When the row was created');
            $table->dateTime('updated_at')->nullable()->comment('When the row was last changed');
            $audit($table);
            $table->softDeletesDatetime()->comment('Soft delete: hidden, kept for history');
            $table->foreign('user_id')->references('user_id')->on('users')->restrictOnDelete();
            $table->foreign('currency_id')->references('currency_id')->on('currencies')->restrictOnDelete();
        });

        Schema::create('departments', function (Blueprint $table) use ($audit) {
            $table->comment('Access sets of a client: which areas a person works in and at what level; Management, Accounts, Sales counter, Warehouse seeded with the first business');
            $table->id('department_id')->comment('Primary key');
            $table->unsignedBigInteger('client_id')->comment('clients.client_id owning the department');
            $table->string('name', 50)->comment('Shown in the employee list, e.g. Sales counter, Warehouse, Accounts');
            $table->jsonb('permissions')->comment('{"areas": {"sales": "edit", "stock": "view", ...}, "money": false}; levels none / view / edit / approve; areas from Department::AREAS');
            $table->boolean('is_system')->default(false)->comment('One of the four seeded departments: editable, never deleted');
            $table->dateTime('created_at')->nullable()->comment('When the row was created');
            $table->dateTime('updated_at')->nullable()->comment('When the row was last changed');
            $audit($table);
            $table->softDeletesDatetime()->comment('Soft delete: hidden, kept for history; only a non-system department with no active employee');
            // Includes deleted rows: adding a deleted name again restores that row.
            $table->unique(['client_id', 'name']);
            // Target of employees' (client_id, department_id) FK: a person only gets a department of the same client.
            $table->unique(['client_id', 'department_id']);
            $table->foreign('client_id')->references('client_id')->on('clients')->restrictOnDelete();
        });

        // ── LEVEL 2 · Business ─────────────────────────────────────────────────

        Schema::create('businesses', function (Blueprint $table) use ($audit) {
            $table->comment('A client\'s shops; each business has its own subscription');
            $table->id('business_id')->comment('Primary key');
            $table->unsignedBigInteger('client_id')->comment('clients.client_id owning the business');
            $table->unsignedBigInteger('user_id')->index()->comment('users.user_id of the owner (same as clients.user_id), kept for direct joins');
            $table->string('name', 150)->comment('Business / shop name');
            $table->string('business_type', 30)->comment('Kind of business: pharmacy, general, electrical, furniture, cafe, other; drives defaults');
            $table->string('business_code', 10)->unique()->comment('System-generated on create (UniqueCode trait), never typed, changed or reused: 10 random chars without 0/O/1/I/L; staff sign in with it');
            $table->string('logo_path')->nullable()->comment('Business logo (PNG / JPG / WebP, max 1 MB, stored as WebP under a random name); NULL = initials');
            $table->string('email', 150)->nullable()->comment('Business email, always lowercase; prefilled from the owner\'s users.email, editable');
            $table->string('phone', 16)->nullable()->comment('Business phone; prefilled from the owner\'s users.phone (NULL when none), editable');
            $table->string('gstin', 15)->nullable()->comment('GST number, printed on tax invoices');
            $table->dateTime('subscription_ends_at')->nullable()->comment('End of the current subscription period, copied from subscriptions for a fast check; NULL = no plan yet');
            $table->jsonb('settings')->nullable()->comment('Business options (invoice footer, delivery charge ...), filled by later modules');
            $table->boolean('is_active')->default(true)->comment('false = business switched off');
            $table->dateTime('created_at')->nullable()->comment('When the row was created');
            $table->dateTime('updated_at')->nullable()->comment('When the row was last changed');
            $audit($table);
            $table->softDeletesDatetime()->comment('Soft delete: hidden, kept for history');
            // Target of every business-level table's (client_id, business_id) FK; also serves "businesses of this client".
            $table->unique(['client_id', 'business_id']);
            $table->foreign('client_id')->references('client_id')->on('clients')->restrictOnDelete();
            $table->foreign('user_id')->references('user_id')->on('users')->restrictOnDelete();
        });

        Schema::create('business_addresses', function (Blueprint $table) use ($audit) {
            $table->comment('Billing and delivery address of a business, one row per business; delivery_* stay NULL while is_delivery_same_as_billing');
            $table->id('business_address_id')->comment('Primary key');
            $table->unsignedBigInteger('client_id')->comment('clients.client_id');
            $table->unsignedBigInteger('business_id')->comment('businesses.business_id');
            $table->string('billing_email', 150)->nullable()->comment('Billing contact email, always lowercase; copied from businesses.email, editable with the address');
            $table->string('billing_phone', 16)->nullable()->comment('Billing contact phone; copied from businesses.phone, editable with the address');
            $table->string('billing_address_line1', 191)->comment('Billing address: building, street');
            $table->string('billing_address_line2', 191)->nullable()->comment('Billing address: area, landmark');
            $table->string('billing_city', 100)->comment('Billing city');
            $table->char('billing_state_code', 2)->nullable()->comment('Billing GST state code: same state = CGST + SGST, other state = IGST');
            $table->string('billing_pincode', 10)->nullable()->comment('Billing PIN code');
            $table->unsignedBigInteger('billing_country_id')->index()->comment('countries.country_id of the billing address');
            $table->boolean('is_delivery_same_as_billing')->default(true)->comment('true = deliveries go to the billing address and the delivery_* columns stay NULL');
            $table->string('delivery_email', 150)->nullable()->comment('Delivery contact email, always lowercase');
            $table->string('delivery_phone', 16)->nullable()->comment('Delivery contact phone');
            $table->string('delivery_address_line1', 191)->nullable()->comment('Delivery address: building, street');
            $table->string('delivery_address_line2', 191)->nullable()->comment('Delivery address: area, landmark');
            $table->string('delivery_city', 100)->nullable()->comment('Delivery city');
            $table->char('delivery_state_code', 2)->nullable()->comment('Delivery GST state code');
            $table->string('delivery_pincode', 10)->nullable()->comment('Delivery PIN code');
            $table->unsignedBigInteger('delivery_country_id')->nullable()->index()->comment('countries.country_id of the delivery address');
            $table->jsonb('meta')->nullable()->comment('Names read without joins: {"billing_country_name": "India", "delivery_country_name": "India"}');
            $table->dateTime('created_at')->nullable()->comment('When the row was created');
            $table->dateTime('updated_at')->nullable()->comment('When the row was last changed');
            $audit($table);
            // One row per business; also the index of the tenant FK.
            $table->unique(['client_id', 'business_id']);
            $table->foreign(['client_id', 'business_id'])->references(['client_id', 'business_id'])->on('businesses')->restrictOnDelete();
            $table->foreign('billing_country_id')->references('country_id')->on('countries')->restrictOnDelete();
            $table->foreign('delivery_country_id')->references('country_id')->on('countries')->restrictOnDelete();
        });

        Schema::create('warehouses', function (Blueprint $table) use ($audit) {
            $table->comment('Stock locations (shop counter, godowns) of a business; "Main" is created with every business');
            $table->id('warehouse_id')->comment('Primary key');
            $table->unsignedBigInteger('client_id')->comment('clients.client_id');
            $table->unsignedBigInteger('business_id')->comment('businesses.business_id');
            $table->string('name', 100)->comment('Warehouse name, e.g. Main, Godown Sector 5');
            $table->string('address_line1', 191)->nullable()->comment('Building, street');
            $table->string('address_line2', 191)->nullable()->comment('Area, landmark');
            $table->string('city', 100)->nullable()->comment('City');
            $table->char('state_code', 2)->nullable()->comment('GST state code');
            $table->string('pincode', 10)->nullable()->comment('PIN code');
            $table->unsignedBigInteger('country_id')->nullable()->index()->comment('countries.country_id');
            $table->jsonb('meta')->nullable()->comment('Names read without joins: {"country_name": "India"}');
            $table->boolean('is_default')->default(false)->comment('Default warehouse used when none is chosen');
            $table->boolean('is_active')->default(true)->comment('false = warehouse switched off');
            $table->dateTime('created_at')->nullable()->comment('When the row was created');
            $table->dateTime('updated_at')->nullable()->comment('When the row was last changed');
            $audit($table);
            $table->softDeletesDatetime()->comment('Soft delete: hidden, kept for history (stock records keep pointing to it); never the last active one');
            $table->index(['client_id', 'business_id', 'is_active']);
            $table->foreign(['client_id', 'business_id'])->references(['client_id', 'business_id'])->on('businesses')->restrictOnDelete();
            $table->foreign('country_id')->references('country_id')->on('countries')->restrictOnDelete();
        });

        Schema::create('employees', function (Blueprint $table) use ($audit) {
            $table->comment('People who work in a business (partner or employee); one user can work in many businesses, with access in each; the owner is never listed here');
            $table->id('employee_id')->comment('Primary key');
            $table->unsignedBigInteger('client_id')->comment('clients.client_id');
            $table->unsignedBigInteger('business_id')->comment('businesses.business_id the person works in');
            $table->unsignedBigInteger('user_id')->nullable()->index()->comment('users.user_id of the partner / employee, set when the invite is accepted; NULL while invited; also serves "businesses this person works in"');
            $table->string('email', 150)->index()->comment('Invited email, always lowercase; accepting needs a sign-in with this verified email; also serves "invites for my email"');
            $table->enum('role', ['partner', 'employee'])->comment('partner = owner-level incl. money data, minus billing / partners / deleting / keys; employee = access from department_id (+ permissions)');
            $table->unsignedBigInteger('department_id')->nullable()->comment('departments.department_id giving an employee their access; NULL for partners');
            $table->jsonb('permissions')->nullable()->comment('Personal changes on top of the department, same shape; NULL = exactly the department');
            $table->enum('status', ['invited', 'active', 'disabled'])->default('invited')->comment('invited = waiting for the person to accept while signed in; disabled = no access to this business only (users.is_active untouched)');
            $table->dateTime('invite_expires_at')->nullable()->comment('Invited: the invite stops working after this (7 days); a resend sets it 7 days ahead again');
            $table->dateTime('created_at')->nullable()->comment('When the row was created');
            $table->dateTime('updated_at')->nullable()->comment('When the row was last changed');
            $audit($table);
            $table->softDeletesDatetime()->comment('Soft delete = removed from the business (tokens revoked); kept so old records still show who did what');
            // Both include deleted rows: inviting a removed email again restores that row.
            $table->unique(['business_id', 'email']);
            $table->unique(['business_id', 'user_id']);
            $table->index(['client_id', 'business_id', 'status']);
            $table->foreign(['client_id', 'business_id'])->references(['client_id', 'business_id'])->on('businesses')->restrictOnDelete();
            $table->foreign(['client_id', 'department_id'])->references(['client_id', 'department_id'])->on('departments')->restrictOnDelete();
            $table->foreign('user_id')->references('user_id')->on('users')->restrictOnDelete();
        });

        Schema::create('subscriptions', function (Blueprint $table) use ($audit) {
            $table->comment('Subscription periods of a business (trial, purchase, renewal); insert-only');
            $table->id('subscription_id')->comment('Primary key');
            $table->unsignedBigInteger('client_id')->comment('clients.client_id');
            $table->unsignedBigInteger('business_id')->comment('businesses.business_id subscribed');
            $table->unsignedBigInteger('plan_id')->index()->comment('plans.plan_id bought (or the trial plan)');
            $table->enum('subscription_status', ['trial', 'active', 'expired', 'cancelled'])->comment('trial / active / expired / cancelled');
            $table->dateTime('starts_at')->comment('Period start; a renewal starts at the previous ends_at, so no paid days are lost');
            $table->dateTime('ends_at')->comment('Period end');
            $table->jsonb('meta')->comment('Plan as bought, kept if the plan changes later: {"plan": {plan_name, duration_count, duration_unit, price, strike_price, max_users, max_warehouses, features}}');
            $table->dateTime('created_at')->nullable()->comment('When the row was created');
            $table->dateTime('updated_at')->nullable()->comment('When the row was last changed');
            $audit($table);
            $table->index(['client_id', 'business_id', 'ends_at']);
            $table->foreign(['client_id', 'business_id'])->references(['client_id', 'business_id'])->on('businesses')->restrictOnDelete();
            $table->foreign('plan_id')->references('plan_id')->on('plans')->restrictOnDelete();
        });

        // ── LEVEL 5 · Logs ─────────────────────────────────────────────────────

        Schema::create('notifications', function (Blueprint $table) use ($audit) {
            $table->comment('Every notification on every channel: queued -> sent / failed; push rows are also the bell feed');
            $table->id('notification_id')->comment('Primary key');
            $table->unsignedBigInteger('user_id')->nullable()->comment('users.user_id it was sent to; NULL for an outside contact or an admin');
            $table->unsignedBigInteger('admin_id')->nullable()->comment('admins.admin_id it was sent to');
            $table->enum('channel', ['email', 'sms', 'whatsapp', 'push'])->comment('Delivery channel');
            $table->string('event_name', 50)->comment('Why it was sent: admin_login_otp, low_stock ...');
            $table->string('recipient', 191)->nullable()->comment('Email (lowercase) or phone; NULL for push (sent to the person\'s devices)');
            $table->string('title', 150)->nullable()->comment('Title / subject');
            $table->text('body')->comment('Message text; a secret (OTP) is masked');
            $table->jsonb('payload')->nullable()->comment('Data for the app: deep link, record ids');
            $table->enum('status', ['queued', 'sent', 'failed'])->default('queued')->comment('queued -> sent / failed');
            $table->string('provider', 30)->nullable()->comment('Who delivered it: smtp, fcm, twilio, log');
            $table->string('provider_message_id', 100)->nullable()->comment('Message id returned by the provider');
            $table->jsonb('delivery_details')->nullable()->comment('Per-device push results / provider response summary');
            $table->string('error_message')->nullable()->comment('Last failure reason');
            $table->unsignedTinyInteger('attempt_count')->default(0)->comment('Send attempts so far');
            $table->dateTime('sent_at')->nullable()->comment('When the provider accepted it');
            $table->dateTime('read_at')->nullable()->comment('When the person read it (push / bell only)');
            $table->dateTime('created_at')->nullable()->index()->comment('When it was fired');
            $table->dateTime('updated_at')->nullable()->comment('When the row last changed');
            $audit($table);
            // Each FK reuses the bell index that starts with its column, so it adds no index of its own.
            $table->index(['user_id', 'channel', 'read_at']);
            $table->index(['admin_id', 'read_at']);
            $table->foreign('user_id')->references('user_id')->on('users')->restrictOnDelete();
            $table->foreign('admin_id')->references('admin_id')->on('admins')->restrictOnDelete();
        });

        Schema::create('z_application_logs', function (Blueprint $table) use ($audit) {
            $table->comment('Audit trail, insert-only: every super-admin write and sign-in attempt; rows older than services.audit_log.retention_days are deleted daily');
            $table->id('application_log_id')->comment('Primary key; the list pages by it, newest first');
            $table->unsignedBigInteger('admin_id')->nullable()->comment('admins.admin_id who did it; NULL for a sign-in attempt with an email no admin has');
            $table->string('module_name', 30)->comment('Area: sign_in ... (ApplicationLog::ADMIN_MODULES)');
            $table->string('action', 30)->comment('What happened: signed_in, failed, signed_out ...');
            $table->unsignedBigInteger('record_id')->nullable()->comment('Primary key of the record it is about');
            $table->jsonb('changed_values')->nullable()->comment('Old -> new values of changed fields, or the sign-in details (email typed, method, reason); never a password or token');
            $table->string('ip_address', 45)->nullable()->comment('IP address the request came from');
            $table->dateTime('created_at')->nullable()->comment('When it happened');
            $table->dateTime('updated_at')->nullable()->comment('Same as created_at: rows are never changed');
            $audit($table, 'admins.admin_id');
            $table->index('created_at');
            // Each filter index ends with the key the list sorts by: InnoDB adds it anyway, PostgreSQL needs it spelt out (and makes no FK index).
            $table->index(['module_name', 'action', 'application_log_id'], 'z_application_logs_module_action_index');
            $table->index(['module_name', 'record_id', 'application_log_id'], 'z_application_logs_module_record_index');
            $table->index(['admin_id', 'application_log_id']);
            $table->foreign('admin_id')->references('admin_id')->on('admins')->restrictOnDelete();
        });

        // ── Module logs: one insert-only z_<module>_logs table per module, read by that module's History tab ──

        $moduleLog = static function (string $name, string $comment, array $keys) use ($audit): void {
            Schema::create("z_{$name}_logs", function (Blueprint $table) use ($name, $comment, $keys, $audit) {
                $table->comment("{$comment}; insert-only, rows older than services.audit_log.retention_days are deleted daily");
                $table->id("{$name}_log_id")->comment('Primary key; the History tab pages by it, newest first');

                foreach ($keys as $column => $parent) {
                    $table->unsignedBigInteger($column)->comment("{$parent}.{$column} the change belongs to");
                }

                $table->string('action', 30)->comment('What happened (ModuleLog::MODULES actions)');
                $table->jsonb('changed_values')->nullable()->comment('Old -> new values of changed fields, or the details of the action; never a password or token');
                $table->string('ip_address', 45)->nullable()->comment('IP address the request came from');
                $table->dateTime('created_at')->nullable()->comment('When it happened');
                $table->dateTime('updated_at')->nullable()->comment('Same as created_at: rows are never changed');
                // created_by is the person who made the change.
                $audit($table);

                // The first key is what the History tab lists by; every key is an FK, so each gets its own index ending in the sort key.
                foreach ($keys as $column => $parent) {
                    $table->index([$column, "{$name}_log_id"]);
                    $table->foreign($column)->references($column)->on($parent)->restrictOnDelete();
                }
                $table->index('created_at');
            });
        };

        $moduleLog('client', 'Company settings changes of a client account', ['client_id' => 'clients']);
        $moduleLog('business', 'Changes to a business: profile, address, logo, trial', ['business_id' => 'businesses']);
        $moduleLog('department', 'Changes to the departments (access sets) of a client', ['client_id' => 'clients', 'department_id' => 'departments']);
        $moduleLog('employee', 'Changes to the staff of a business: invites, access, disable, remove', ['business_id' => 'businesses', 'employee_id' => 'employees']);
    }

    public function down(): void
    {
        foreach (['z_employee_logs', 'z_department_logs', 'z_business_logs', 'z_client_logs', 'z_application_logs', 'notifications', 'subscriptions', 'employees', 'warehouses', 'business_addresses', 'businesses', 'departments', 'clients', 'personal_access_tokens', 'users', 'password_reset_tokens', 'plans', 'countries', 'currencies', 'admins', 'failed_jobs', 'jobs', 'cache_locks', 'cache'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
