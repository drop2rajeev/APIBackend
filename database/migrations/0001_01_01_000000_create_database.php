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

        Schema::create('templates', function (Blueprint $table) use ($audit) {
            $table->comment('Document, email, SMS and push templates; client_id NULL = platform default set by the super admin');
            $table->id('template_id')->comment('Primary key');
            $table->unsignedBigInteger('client_id')->nullable()->comment('clients.client_id owning a customised copy; NULL = platform template');
            $table->unsignedBigInteger('parent_template_id')->nullable()->comment('templates.template_id of the platform template this copy started from');
            $table->enum('template_type', ['tax_invoice', 'commercial_invoice', 'credit_note', 'email', 'sms', 'push'])->comment('What it renders');
            $table->string('event_key', 50)->comment('Event it serves (order_confirmed, payment_link, otp ...); "document" for invoice / credit-note designs');
            $table->string('name', 100)->comment('Name shown in pickers, e.g. Classic GST invoice');
            $table->string('subject', 200)->nullable()->comment('Email subject / push title; placeholders allowed');
            $table->mediumText('body')->comment('HTML (documents, email) or plain text (SMS, push) with {{placeholders}}; rendered by TemplateHandler, never Blade');
            $table->string('dlt_template_id', 30)->nullable()->comment('India DLT template id an SMS text is registered under');
            $table->boolean('is_default')->default(false)->comment('Platform template used when a client has no choice / copy of this type + event');
            $table->boolean('is_active')->default(true)->comment('false = hidden from pickers, never used');
            $table->dateTime('created_at')->nullable()->comment('When the row was created');
            $table->dateTime('updated_at')->nullable()->comment('When the row was last changed');
            $audit($table);
            $table->index(['template_type', 'event_key', 'client_id']);
            $table->foreign('client_id')->references('client_id')->on('clients')->restrictOnDelete();
            $table->foreign('parent_template_id')->references('template_id')->on('templates')->restrictOnDelete();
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

        Schema::create('client_integrations', function (Blueprint $table) use ($audit) {
            $table->comment("A client's own SMS / email / push / payment-gateway account; secrets encrypted, never logged or returned");
            $table->id('client_integration_id')->comment('Primary key');
            $table->unsignedBigInteger('client_id')->comment('clients.client_id');
            $table->unsignedBigInteger('business_id')->nullable()->comment('businesses.business_id when only one business uses it (e.g. its own bank account); NULL = all businesses');
            $table->enum('channel', ['sms', 'email', 'push', 'payment'])->comment('What it is used for');
            $table->string('provider', 30)->comment('msg91, twilio, gupshup, smtp, ses, fcm, razorpay, phonepe');
            $table->text('credentials')->comment('Encrypted JSON (Laravel encrypted cast) of keys / secrets; masked in every response');
            $table->jsonb('settings')->nullable()->comment('Non-secret options: sender id, from name / address, mode sandbox / live');
            $table->boolean('is_active')->default(false)->comment('true = used instead of the platform default for this channel');
            $table->dateTime('last_tested_at')->nullable()->comment('When "Send test" last ran');
            $table->string('last_test_error', 255)->nullable()->comment('NULL = last test passed');
            $table->dateTime('created_at')->nullable()->comment('When the row was created');
            $table->dateTime('updated_at')->nullable()->comment('When the row was last changed');
            $audit($table);
            $table->index(['client_id', 'channel', 'is_active']);
            $table->foreign('client_id')->references('client_id')->on('clients')->restrictOnDelete();
            $table->foreign('business_id')->references('business_id')->on('businesses')->restrictOnDelete();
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

        // ── LEVEL 3 · Catalogue & stock ────────────────────────────────────────

        Schema::create('categories', function (Blueprint $table) use ($audit) {
            $table->comment('Product categories of a business');
            $table->id('category_id')->comment('Primary key');
            $table->unsignedBigInteger('client_id')->comment('clients.client_id');
            $table->unsignedBigInteger('business_id')->comment('businesses.business_id');
            $table->string('name', 100)->comment('Category name, unique within the business');
            $table->dateTime('created_at')->nullable()->comment('When the row was created');
            $table->dateTime('updated_at')->nullable()->comment('When the row was last changed');
            $audit($table);
            $table->unique(['business_id', 'name']);
            $table->foreign(['client_id', 'business_id'])->references(['client_id', 'business_id'])->on('businesses')->restrictOnDelete();
        });

        Schema::create('products', function (Blueprint $table) use ($audit) {
            $table->comment('Product catalogue of a business');
            $table->id('product_id')->comment('Primary key');
            $table->unsignedBigInteger('client_id')->comment('clients.client_id');
            $table->unsignedBigInteger('business_id')->comment('businesses.business_id');
            $table->unsignedBigInteger('category_id')->nullable()->comment('categories.category_id; NULL = uncategorised');
            $table->string('name', 150)->comment('Product name');
            $table->string('sku', 50)->nullable()->comment('The business\'s own product code, unique within the business; cleared on delete so it can be reused');
            $table->string('barcode', 50)->nullable()->comment('Barcode scanned at billing / receiving: the maker\'s EAN / UPC, or one generated here (EAN-13 starting 2, from product_id); cleared on delete so it can be reused');
            $table->string('hsn_code', 10)->nullable()->comment('GST HSN code printed on invoices');
            $table->string('unit', 10)->comment('Unit of measure: pcs, kg, ltr, strip, box ...');
            $table->decimal('cost_price', 12, 2)->default(0)->comment('Real cost: weighted average of the cost of stock received (opening stock, purchase receipts)');
            $table->decimal('sale_price', 12, 2)->default(0)->comment('Selling price');
            $table->decimal('mrp', 12, 2)->nullable()->comment('Maximum retail price');
            $table->decimal('tax_rate', 5, 2)->default(0)->comment('GST percent');
            $table->decimal('total_stock_quantity', 12, 3)->default(0)->comment('Stock across all warehouses (sum of stocks.quantity), kept in sync in the same transaction');
            $table->boolean('track_batch')->default(false)->comment('true = batch number and expiry tracked (medicines)');
            $table->boolean('is_active')->default(true)->comment('false = hidden from billing');
            $table->dateTime('created_at')->nullable()->comment('When the row was created');
            $table->dateTime('updated_at')->nullable()->comment('When the row was last changed');
            $audit($table);
            $table->softDeletesDatetime()->comment('Soft delete: hidden, kept for history (stock and sales rows keep pointing to it)');
            $table->index(['business_id', 'name']);
            $table->unique(['business_id', 'barcode']);
            $table->unique(['business_id', 'sku']);
            $table->foreign(['client_id', 'business_id'])->references(['client_id', 'business_id'])->on('businesses')->restrictOnDelete();
            $table->foreign('category_id')->references('category_id')->on('categories')->restrictOnDelete();
        });

        Schema::create('stocks', function (Blueprint $table) use ($audit) {
            $table->comment('Stock of each product in each warehouse; one row per warehouse x product, created when the product is registered');
            $table->id('stock_id')->comment('Primary key');
            $table->unsignedBigInteger('client_id')->comment('clients.client_id');
            $table->unsignedBigInteger('business_id')->comment('businesses.business_id');
            $table->unsignedBigInteger('warehouse_id')->comment('warehouses.warehouse_id');
            $table->unsignedBigInteger('product_id')->comment('products.product_id');
            $table->decimal('quantity', 12, 3)->default(0)->comment('Quantity on hand in this warehouse');
            $table->decimal('low_stock_quantity', 12, 3)->default(0)->comment('Warning level for this warehouse');
            $table->boolean('is_low_stock')->nullable()->storedAs('quantity <= low_stock_quantity')->comment('Calculated by the database: quantity <= low_stock_quantity');
            $table->dateTime('created_at')->nullable()->comment('When the row was created');
            $table->dateTime('updated_at')->nullable()->comment('When the row was last changed');
            $audit($table);
            $table->index(['business_id', 'is_low_stock']);
            $table->unique(['warehouse_id', 'product_id']);
            $table->foreign(['client_id', 'business_id'])->references(['client_id', 'business_id'])->on('businesses')->restrictOnDelete();
            $table->foreign('warehouse_id')->references('warehouse_id')->on('warehouses')->restrictOnDelete();
            $table->foreign('product_id')->references('product_id')->on('products')->restrictOnDelete();
        });

        Schema::create('product_batches', function (Blueprint $table) use ($audit) {
            $table->comment('Batches with expiry and exact cost, for products with track_batch = true; one batch can be split across warehouses');
            $table->id('product_batch_id')->comment('Primary key');
            $table->unsignedBigInteger('client_id')->comment('clients.client_id');
            $table->unsignedBigInteger('business_id')->comment('businesses.business_id');
            $table->unsignedBigInteger('warehouse_id')->comment('warehouses.warehouse_id holding this part of the batch');
            $table->unsignedBigInteger('product_id')->comment('products.product_id');
            $table->string('batch_number', 50)->comment('Batch number printed on the pack');
            $table->date('expiry_date')->nullable()->comment('Expiry date, for the expiring-soon warning');
            $table->decimal('quantity', 12, 3)->default(0)->comment('Quantity of this batch in this warehouse');
            $table->decimal('unit_cost', 12, 2)->default(0)->comment('Exact landed cost of one unit of this batch');
            $table->decimal('mrp', 12, 2)->nullable()->comment('MRP of this batch (can differ between batches)');
            $table->dateTime('created_at')->nullable()->comment('When the row was created');
            $table->dateTime('updated_at')->nullable()->comment('When the row was last changed');
            $audit($table);
            $table->index(['business_id', 'expiry_date']);
            $table->unique(['product_id', 'warehouse_id', 'batch_number']);
            $table->foreign(['client_id', 'business_id'])->references(['client_id', 'business_id'])->on('businesses')->restrictOnDelete();
            $table->foreign('warehouse_id')->references('warehouse_id')->on('warehouses')->restrictOnDelete();
            $table->foreign('product_id')->references('product_id')->on('products')->restrictOnDelete();
        });

        Schema::create('stock_movements', function (Blueprint $table) use ($audit) {
            $table->comment('Ledger of every stock in / out per warehouse; rows are never edited');
            $table->id('stock_movement_id')->comment('Primary key');
            $table->unsignedBigInteger('client_id')->comment('clients.client_id');
            $table->unsignedBigInteger('business_id')->comment('businesses.business_id');
            $table->unsignedBigInteger('warehouse_id')->comment('warehouses.warehouse_id where stock moved');
            $table->unsignedBigInteger('product_id')->comment('products.product_id');
            $table->unsignedBigInteger('product_batch_id')->nullable()->comment('product_batches.product_batch_id, for batch-tracked products');
            $table->enum('movement_type', ['opening', 'purchase', 'sale', 'purchase_return', 'sale_return', 'adjustment', 'transfer_out', 'transfer_in'])->comment('Why stock moved; a warehouse-to-warehouse move is a transfer_out + transfer_in pair');
            $table->decimal('quantity', 12, 3)->comment('Signed quantity: + in, - out');
            $table->decimal('balance_quantity', 12, 3)->comment('Stock in this warehouse after this movement');
            $table->decimal('unit_cost', 12, 2)->comment('Cost of one unit in this movement, for stock valuation');
            $table->string('reference_type', 20)->nullable()->comment('Document that caused it: order, purchase, stock_movement (transfer pair)');
            $table->unsignedBigInteger('reference_id')->nullable()->comment('ID of that document');
            $table->string('remarks', 255)->nullable()->comment('Reason, e.g. damaged in transit');
            $table->dateTime('created_at')->nullable()->comment('When the row was created');
            $table->dateTime('updated_at')->nullable()->comment('When the row was last changed');
            $audit($table);
            $table->index(['business_id', 'product_id', 'created_at']);
            $table->index(['business_id', 'created_at']);
            $table->foreign(['client_id', 'business_id'])->references(['client_id', 'business_id'])->on('businesses')->restrictOnDelete();
            $table->foreign('warehouse_id')->references('warehouse_id')->on('warehouses')->restrictOnDelete();
            $table->foreign('product_id')->references('product_id')->on('products')->restrictOnDelete();
            $table->foreign('product_batch_id')->references('product_batch_id')->on('product_batches')->restrictOnDelete();
        });

        // ── LEVEL 4 · Trade ────────────────────────────────────────────────────

        Schema::create('parties', function (Blueprint $table) use ($audit) {
            $table->comment('Customers, suppliers and referrers of a business in one table; one party can hold several roles');
            $table->id('party_id')->comment('Primary key');
            $table->unsignedBigInteger('client_id')->comment('clients.client_id');
            $table->unsignedBigInteger('business_id')->comment('businesses.business_id');
            $table->boolean('is_customer')->default(false)->comment('true = buys from the business');
            $table->boolean('is_supplier')->default(false)->comment('true = sells to the business');
            $table->boolean('is_referrer')->default(false)->comment('true = refers customers or receives commission on orders (electrician, doctor, agent)');
            $table->string('name', 150)->comment('Party name');
            $table->string('phone', 20)->nullable()->comment('Phone, unique within the business; cleared on delete so it can be reused');
            $table->string('email', 150)->nullable()->comment('Email, always lowercase');
            $table->string('gstin', 15)->nullable()->comment('GST number of the party');
            $table->decimal('balance_amount', 12, 2)->default(0)->comment('Running dues (khata): + party owes the business, - business owes the party');
            $table->unsignedBigInteger('referred_by_party_id')->nullable()->comment('parties.party_id who referred this customer; recorded only (like users.referrer_user_id), earns nothing automatically');
            $table->dateTime('created_at')->nullable()->comment('When the row was created');
            $table->dateTime('updated_at')->nullable()->comment('When the row was last changed');
            $audit($table);
            $table->softDeletesDatetime()->comment('Soft delete: hidden, kept for history (orders and purchases keep pointing to it)');
            $table->index(['business_id', 'name']);
            $table->unique(['business_id', 'phone']);
            $table->foreign(['client_id', 'business_id'])->references(['client_id', 'business_id'])->on('businesses')->restrictOnDelete();
            $table->foreign('referred_by_party_id')->references('party_id')->on('parties')->restrictOnDelete();
        });

        Schema::create('party_addresses', function (Blueprint $table) use ($audit) {
            $table->comment('Billing / delivery addresses of a customer or supplier; one default per party');
            $table->id('party_address_id')->comment('Primary key');
            $table->unsignedBigInteger('client_id')->comment('clients.client_id');
            $table->unsignedBigInteger('business_id')->comment('businesses.business_id');
            $table->unsignedBigInteger('party_id')->comment('parties.party_id');
            $table->string('label', 30)->nullable()->comment('Home, Office, Clinic ...');
            $table->string('contact_phone', 20)->nullable()->comment('Phone for delivery at this address, when not the party phone');
            $table->string('address_line1', 191)->comment('Building, street');
            $table->string('address_line2', 191)->nullable()->comment('Area, landmark');
            $table->string('city', 100)->comment('City');
            $table->char('state_code', 2)->nullable()->comment('GST state code: decides CGST+SGST or IGST');
            $table->string('pincode', 10)->nullable()->comment('PIN code');
            $table->char('country_code', 2)->default('IN')->comment('ISO country code; non-IN = export');
            $table->boolean('is_billing')->default(true)->comment('Can be used as billing address');
            $table->boolean('is_delivery')->default(true)->comment('Can be used as delivery address');
            $table->boolean('is_default')->default(false)->comment('Preselected on a new order; one per party (enforced in PartyService)');
            $table->dateTime('created_at')->nullable()->comment('When the row was created');
            $table->dateTime('updated_at')->nullable()->comment('When the row was last changed');
            $audit($table);
            $table->index(['party_id', 'is_default']);
            $table->foreign(['client_id', 'business_id'])->references(['client_id', 'business_id'])->on('businesses')->restrictOnDelete();
            $table->foreign('party_id')->references('party_id')->on('parties')->restrictOnDelete();
        });

        Schema::create('purchases', function (Blueprint $table) use ($audit) {
            $table->comment('Purchases from suppliers (procurement) and purchase returns');
            $table->id('purchase_id')->comment('Primary key');
            $table->unsignedBigInteger('client_id')->comment('clients.client_id');
            $table->unsignedBigInteger('business_id')->comment('businesses.business_id');
            $table->unsignedBigInteger('supplier_party_id')->comment('parties.party_id of the supplier');
            $table->unsignedBigInteger('warehouse_id')->comment('warehouses.warehouse_id receiving the goods');
            $table->enum('purchase_type', ['purchase', 'return'])->default('purchase')->comment('purchase or a return to the supplier');
            $table->unsignedBigInteger('parent_purchase_id')->nullable()->comment('purchases.purchase_id this return belongs to');
            $table->string('purchase_no', 30)->nullable()->comment('Purchase number, per business per financial year; given on receive, so a cancelled draft never uses one up');
            $table->unsignedSmallInteger('financial_year')->nullable()->comment('Start year of the client financial year the number belongs to (2026 = 2026-27); fixed at numbering, never recomputed');
            $table->unsignedInteger('sequence_no')->nullable()->comment('Numeric part of the document number inside that financial year; next = max + 1');
            $table->string('supplier_invoice_no', 50)->nullable()->comment('The supplier\'s own bill number');
            $table->date('purchase_date')->comment('Purchase date');
            $table->enum('status', ['draft', 'ordered', 'received', 'cancelled'])->default('draft')->comment('draft -> ordered -> received (stock comes in) / cancelled');
            $table->enum('return_status', ['requested', 'sent', 'refunded', 'rejected'])->nullable()->comment('Returns only: requested -> sent (stock out) -> refunded (money or vendor credit back) / rejected');
            $table->enum('refund_method', ['cash', 'bank', 'vendor_credit'])->nullable()->comment('Returns only: how the supplier pays back; vendor_credit = lowers what the business owes (parties.balance_amount)');
            $table->jsonb('party_info')->nullable()->comment('Supplier details frozen when received (name, phone, gstin, address)');
            $table->jsonb('business_info')->nullable()->comment('Own business details frozen when received (name, gstin, address)');
            $table->decimal('subtotal', 12, 2)->default(0)->comment('Sum of line totals before discount and tax');
            $table->decimal('discount_amount', 12, 2)->default(0)->comment('Discount on the whole purchase; spread into each line\'s landed cost');
            $table->decimal('other_charges_amount', 12, 2)->default(0)->comment('Freight, loading etc.; spread into each line\'s landed cost');
            $table->decimal('tax_total', 12, 2)->default(0)->comment('Total GST');
            $table->decimal('grand_total', 12, 2)->default(0)->comment('Amount payable to the supplier');
            $table->decimal('paid_amount', 12, 2)->default(0)->comment('Paid so far (sum of payments)');
            $table->enum('payment_status', ['unpaid', 'partial', 'paid'])->default('unpaid')->comment('unpaid / partial / paid');
            $table->string('remarks', 255)->nullable()->comment('Free-text remarks');
            $table->dateTime('created_at')->nullable()->comment('When the row was created');
            $table->dateTime('updated_at')->nullable()->comment('When the row was last changed');
            $audit($table);
            $table->index(['business_id', 'purchase_date']);
            $table->index(['business_id', 'supplier_party_id']);
            $table->index(['business_id', 'status']);
            $table->unique(['business_id', 'financial_year', 'sequence_no']);
            $table->unique(['business_id', 'purchase_no']);
            $table->foreign(['client_id', 'business_id'])->references(['client_id', 'business_id'])->on('businesses')->restrictOnDelete();
            $table->foreign('supplier_party_id')->references('party_id')->on('parties')->restrictOnDelete();
            $table->foreign('warehouse_id')->references('warehouse_id')->on('warehouses')->restrictOnDelete();
            $table->foreign('parent_purchase_id')->references('purchase_id')->on('purchases')->restrictOnDelete();
        });

        Schema::create('purchase_items', function (Blueprint $table) use ($audit) {
            $table->comment('Lines of a purchase');
            $table->id('purchase_item_id')->comment('Primary key');
            $table->unsignedBigInteger('purchase_id')->comment('purchases.purchase_id');
            $table->unsignedBigInteger('product_id')->comment('products.product_id');
            $table->string('batch_number', 50)->nullable()->comment('Batch number, for batch-tracked products');
            $table->date('expiry_date')->nullable()->comment('Batch expiry date');
            $table->decimal('quantity', 12, 3)->comment('Quantity bought');
            $table->decimal('unit_price', 12, 2)->comment('Price per unit from the supplier, before GST');
            $table->decimal('tax_rate', 5, 2)->default(0)->comment('GST percent');
            $table->decimal('tax_amount', 12, 2)->default(0)->comment('GST on this line');
            $table->decimal('line_total', 12, 2)->comment('quantity x unit_price');
            $table->decimal('landed_cost', 12, 2)->default(0)->comment('Real cost of one unit incl. its share of other charges less discount; feeds products.cost_price');
            $table->dateTime('created_at')->nullable()->comment('When the row was created');
            $table->dateTime('updated_at')->nullable()->comment('When the row was last changed');
            $audit($table);
            $table->index('purchase_id');
            $table->foreign('purchase_id')->references('purchase_id')->on('purchases')->restrictOnDelete();
            $table->foreign('product_id')->references('product_id')->on('products')->restrictOnDelete();
        });

        Schema::create('orders', function (Blueprint $table) use ($audit) {
            $table->comment('Sales (held bills and quotations as drafts) and sale returns; payment can be taken later, in full or in parts');
            $table->id('order_id')->comment('Primary key');
            $table->unsignedBigInteger('client_id')->comment('clients.client_id');
            $table->unsignedBigInteger('business_id')->comment('businesses.business_id');
            $table->unsignedBigInteger('customer_party_id')->nullable()->comment('parties.party_id of the customer; NULL = walk-in');
            $table->unsignedBigInteger('warehouse_id')->comment('warehouses.warehouse_id the goods leave from');
            $table->enum('order_type', ['sale', 'return'])->default('sale')->comment('sale or a return from the customer');
            $table->unsignedBigInteger('parent_order_id')->nullable()->comment('Return: the sale it returns; exchange sale: the return whose value it uses');
            $table->string('order_no', 30)->nullable()->comment('Order number, per business per financial year; given on confirm, so a held / abandoned draft never uses one up');
            $table->string('hold_label', 30)->nullable()->comment('Held bill: short tag to find it again (Token 7, Blue shirt) when there is no customer yet');
            $table->date('order_date')->comment('Order date');
            $table->enum('status', ['draft', 'confirmed', 'cancelled'])->default('draft')->comment('draft (held bill at the counter, or a quotation; stock not reserved) -> confirmed (stock goes out) / cancelled');
            $table->enum('return_status', ['requested', 'approved', 'received', 'refunded', 'rejected'])->nullable()->comment('Returns only: requested -> approved -> received (stock back) -> refunded / rejected');
            $table->enum('refund_method', ['cash', 'bank', 'credit_note', 'account', 'exchange'])->nullable()->comment('Returns only: cash / bank = money-out payments, credit_note = credit_notes row, account = kept on the customer balance (lowers what they owe), exchange = value used on a new sale');
            $table->string('return_reason', 100)->nullable()->comment('Returns only: damaged, wrong item, not needed, expired ...');
            $table->enum('payment_status', ['unpaid', 'partial', 'paid'])->default('unpaid')->comment('unpaid / partial / paid, recomputed from payments');
            $table->jsonb('party_info')->nullable()->comment('Customer details frozen at confirm (name, phone, gstin, billing + delivery address); NULL = walk-in');
            $table->jsonb('business_info')->nullable()->comment('Own business details frozen at confirm; invoices print from these, never from live rows');
            $table->enum('delivery_method', ['pickup', 'delivery'])->default('pickup')->comment('pickup = customer takes it (no charge); delivery = the business delivers to the delivery address in party_info');
            $table->decimal('subtotal', 12, 2)->default(0)->comment('Sum of line quantity x unit price before discounts, without GST');
            $table->decimal('discount_amount', 12, 2)->default(0)->comment('All discounts of the order (line + bill), without GST');
            $table->decimal('shipping_charge', 12, 2)->default(0)->comment('Delivery charge before GST; 0 for pickup; GST on it at the main item rate is in tax_total');
            $table->decimal('tax_total', 12, 2)->default(0)->comment('Total GST');
            $table->decimal('round_off_amount', 12, 2)->default(0)->comment('Rounding to the nearest rupee');
            $table->decimal('grand_total', 12, 2)->default(0)->comment('Amount payable: subtotal - discount_amount + shipping_charge + tax_total + round_off_amount');
            $table->decimal('paid_amount', 12, 2)->default(0)->comment('Received so far (sum of payments)');
            $table->decimal('cost_total', 12, 2)->default(0)->comment('Total cost of goods sold, frozen at confirm; margin = subtotal - discount_amount - cost_total');
            $table->decimal('commission_total', 12, 2)->default(0)->comment('Commission set on this order (commissions.commission_amount); internal, never printed');
            $table->string('remarks', 255)->nullable()->comment('Free-text remarks');
            $table->dateTime('created_at')->nullable()->comment('When the row was created');
            $table->dateTime('updated_at')->nullable()->comment('When the row was last changed');
            $audit($table);
            $table->unsignedSmallInteger('financial_year')->nullable()->comment('Start year of the client financial year the number belongs to (2026 = 2026-27); fixed at numbering, never recomputed');
            $table->unsignedInteger('sequence_no')->nullable()->comment('Numeric part of the document number inside that financial year; next = max + 1');
            $table->string('idempotency_key', 36)->nullable()->comment('UUID sent by the app per bill; a retried request finds the first order instead of creating a second');
            $table->index(['business_id', 'created_by']);
            $table->index(['business_id', 'customer_party_id']);
            $table->index(['business_id', 'order_date']);
            $table->index(['business_id', 'status']);
            $table->index(['client_id', 'order_date']);
            $table->unique(['business_id', 'financial_year', 'sequence_no']);
            $table->unique(['business_id', 'idempotency_key']);
            $table->unique(['business_id', 'order_no']);
            $table->foreign(['client_id', 'business_id'])->references(['client_id', 'business_id'])->on('businesses')->restrictOnDelete();
            $table->foreign('customer_party_id')->references('party_id')->on('parties')->restrictOnDelete();
            $table->foreign('warehouse_id')->references('warehouse_id')->on('warehouses')->restrictOnDelete();
            $table->foreign('parent_order_id')->references('order_id')->on('orders')->restrictOnDelete();
        });

        Schema::create('order_items', function (Blueprint $table) use ($audit) {
            $table->comment('Lines of an order; name, HSN, unit and cost frozen at sale');
            $table->id('order_item_id')->comment('Primary key');
            $table->unsignedBigInteger('order_id')->comment('orders.order_id');
            $table->unsignedBigInteger('product_id')->comment('products.product_id');
            $table->unsignedBigInteger('product_batch_id')->nullable()->comment('product_batches.product_batch_id sold from');
            $table->string('product_name', 150)->comment('Product name frozen at sale');
            $table->string('hsn_code', 10)->nullable()->comment('HSN code frozen at sale');
            $table->string('unit', 10)->comment('Unit frozen at sale');
            $table->decimal('quantity', 12, 3)->comment('Quantity sold');
            $table->decimal('unit_price', 12, 2)->comment('Selling price per unit without GST (worked out from the GST-inclusive price)');
            $table->decimal('discount_amount', 12, 2)->default(0)->comment('Discount on this line incl. its share of the bill discount, without GST');
            $table->decimal('tax_rate', 5, 2)->default(0)->comment('GST percent');
            $table->decimal('tax_amount', 12, 2)->default(0)->comment('GST on this line');
            $table->decimal('line_total', 12, 2)->comment('quantity x unit_price - discount_amount (taxable value)');
            $table->decimal('unit_cost', 12, 2)->default(0)->comment('Cost of one unit at the moment of sale, for margin');
            $table->unsignedBigInteger('parent_order_item_id')->nullable()->comment('Return lines: the sold line returned; total returned qty never exceeds it');
            $table->boolean('is_restocked')->default(true)->comment('Return lines: false = damaged / expired, written off instead of going back to stock');
            $table->dateTime('created_at')->nullable()->comment('When the row was created');
            $table->dateTime('updated_at')->nullable()->comment('When the row was last changed');
            $audit($table);
            $table->index('order_id');
            $table->foreign('order_id')->references('order_id')->on('orders')->restrictOnDelete();
            $table->foreign('product_id')->references('product_id')->on('products')->restrictOnDelete();
            $table->foreign('product_batch_id')->references('product_batch_id')->on('product_batches')->restrictOnDelete();
            $table->foreign('parent_order_item_id')->references('order_item_id')->on('order_items')->restrictOnDelete();
        });

        Schema::create('invoices', function (Blueprint $table) use ($audit) {
            $table->comment('Tax and commercial (export) invoices of an order; details come from the order snapshot');
            $table->id('invoice_id')->comment('Primary key');
            $table->unsignedBigInteger('client_id')->comment('clients.client_id');
            $table->unsignedBigInteger('business_id')->comment('businesses.business_id');
            $table->unsignedBigInteger('order_id')->comment('orders.order_id invoiced');
            $table->enum('invoice_type', ['tax', 'commercial'])->comment('tax (GST invoice) or commercial (export)');
            $table->string('invoice_no', 30)->comment('Invoice number, per business per type per financial year');
            $table->date('invoice_date')->comment('Invoice date');
            $table->char('currency', 3)->default('INR')->comment('Invoice currency');
            $table->decimal('exchange_rate', 12, 6)->nullable()->comment('INR per unit of a foreign currency (commercial invoices)');
            $table->decimal('grand_total', 12, 2)->comment('Invoice amount');
            $table->jsonb('export_details')->nullable()->comment('Export details as JSON: incoterms, ports, country of origin, weights');
            $table->unsignedBigInteger('template_id')->nullable()->comment('templates.template_id it was rendered with');
            $table->string('file_path', 255)->nullable()->comment('Stored path of the generated PDF (never a URL)');
            $table->dateTime('created_at')->nullable()->comment('When the row was created');
            $table->dateTime('updated_at')->nullable()->comment('When the row was last changed');
            $audit($table);
            $table->enum('status', ['issued', 'cancelled'])->default('issued')->comment('cancelled keeps its number (GST); a correction is a credit note, never an edit');
            $table->unsignedSmallInteger('financial_year')->nullable()->comment('Start year of the client financial year the number belongs to (2026 = 2026-27); fixed at numbering, never recomputed');
            $table->unsignedInteger('sequence_no')->nullable()->comment('Numeric part of the document number inside that financial year; next = max + 1');
            $table->unique(['business_id', 'invoice_type', 'financial_year', 'sequence_no'], 'invoices_business_type_year_sequence_unique');
            $table->unique(['business_id', 'invoice_type', 'invoice_no']);
            $table->unique(['order_id', 'invoice_type']);
            $table->foreign(['client_id', 'business_id'])->references(['client_id', 'business_id'])->on('businesses')->restrictOnDelete();
            $table->foreign('order_id')->references('order_id')->on('orders')->restrictOnDelete();
            $table->foreign('template_id')->references('template_id')->on('templates')->restrictOnDelete();
        });

        Schema::create('credit_notes', function (Blueprint $table) use ($audit) {
            $table->comment('Store credit of a customer (sales return or goodwill); used up as a payment on later orders');
            $table->id('credit_note_id')->comment('Primary key');
            $table->unsignedBigInteger('client_id')->comment('clients.client_id');
            $table->unsignedBigInteger('business_id')->comment('businesses.business_id');
            $table->unsignedBigInteger('party_id')->comment('parties.party_id of the customer it belongs to');
            $table->unsignedBigInteger('order_id')->nullable()->comment('orders.order_id it came from (the return order)');
            $table->enum('source', ['return', 'manual'])->comment('Why it was issued');
            $table->string('credit_note_no', 30)->comment('Number per business per financial year, e.g. CN/2026-27/0007');
            $table->date('credit_note_date')->comment('Issue date');
            $table->decimal('amount', 12, 2)->comment('Credit issued');
            $table->decimal('used_amount', 12, 2)->default(0)->comment('Sum of payments made with it; balance = amount - used_amount');
            $table->date('expires_on')->nullable()->comment('Last day it can be used; NULL = never expires');
            $table->enum('status', ['open', 'used', 'expired', 'cancelled'])->default('open')->comment('open while balance > 0; expiry is checked by date');
            $table->string('remarks', 255)->nullable()->comment('Free-text remarks');
            $table->dateTime('created_at')->nullable()->comment('When the row was created');
            $table->dateTime('updated_at')->nullable()->comment('When the row was last changed');
            $audit($table);
            $table->unsignedSmallInteger('financial_year')->nullable()->comment('Start year of the client financial year the number belongs to (2026 = 2026-27); fixed at numbering, never recomputed');
            $table->unsignedInteger('sequence_no')->nullable()->comment('Numeric part of the document number inside that financial year; next = max + 1');
            $table->index(['party_id', 'status']);
            $table->unique(['business_id', 'credit_note_no']);
            $table->unique(['business_id', 'financial_year', 'sequence_no']);
            $table->foreign(['client_id', 'business_id'])->references(['client_id', 'business_id'])->on('businesses')->restrictOnDelete();
            $table->foreign('party_id')->references('party_id')->on('parties')->restrictOnDelete();
            $table->foreign('order_id')->references('order_id')->on('orders')->restrictOnDelete();
        });

        Schema::create('payments', function (Blueprint $table) use ($audit) {
            $table->comment('Money received from customers and paid to suppliers / referrers; several part payments per order or purchase allowed; insert-only');
            $table->id('payment_id')->comment('Primary key');
            $table->unsignedBigInteger('client_id')->comment('clients.client_id');
            $table->unsignedBigInteger('business_id')->comment('businesses.business_id');
            $table->unsignedBigInteger('party_id')->nullable()->comment('parties.party_id who paid or was paid');
            $table->enum('payment_direction', ['received', 'paid'])->comment('received = money in, paid = money out');
            $table->enum('reference_type', ['order', 'purchase', 'commission'])->nullable()->comment('What it settles; NULL = advance / on-account');
            $table->unsignedBigInteger('reference_id')->nullable()->comment('order_id, purchase_id or commission_id it settles');
            $table->decimal('amount', 12, 2)->comment('Amount of this payment (can be a part payment); always above zero');
            $table->enum('payment_method', ['cash', 'upi', 'card', 'bank', 'gateway', 'credit_note', 'other'])->comment('How it was paid; gateway = payment link / payout through the client\'s own gateway');
            $table->unsignedBigInteger('credit_note_id')->nullable()->comment('credit_notes.credit_note_id used (payment_method credit_note)');
            $table->string('transaction_reference', 100)->nullable()->comment('UTR / cheque / card / gateway payment id');
            $table->unsignedBigInteger('reversed_payment_id')->nullable()->unique()->comment('A reversal: the payment it cancels (payments are insert-only; a mistake is a new opposite row, needs Approve on Payments)');
            $table->string('idempotency_key', 36)->nullable()->comment('UUID sent by the app; a retried request finds the first payment instead of recording it twice');
            $table->date('payment_date')->comment('Date of payment');
            $table->string('remarks', 255)->nullable()->comment('Free-text remarks');
            $table->dateTime('created_at')->nullable()->comment('When the row was created');
            $table->dateTime('updated_at')->nullable()->comment('When the row was last changed');
            $audit($table);
            $table->index(['business_id', 'party_id']);
            $table->index(['business_id', 'payment_date']);
            $table->index(['reference_type', 'reference_id']);
            $table->unique(['business_id', 'idempotency_key']);
            $table->foreign(['client_id', 'business_id'])->references(['client_id', 'business_id'])->on('businesses')->restrictOnDelete();
            $table->foreign('party_id')->references('party_id')->on('parties')->restrictOnDelete();
            $table->foreign('reversed_payment_id')->references('payment_id')->on('payments')->restrictOnDelete();
            $table->foreign('credit_note_id')->references('credit_note_id')->on('credit_notes')->restrictOnDelete();
        });

        Schema::create('commissions', function (Blueprint $table) use ($audit) {
            $table->comment('Commission set by hand on an order (who + how much); internal, never printed; payable once the order is fully paid');
            $table->id('commission_id')->comment('Primary key');
            $table->unsignedBigInteger('client_id')->comment('clients.client_id');
            $table->unsignedBigInteger('business_id')->comment('businesses.business_id');
            $table->unsignedBigInteger('party_id')->comment('parties.party_id the commission is paid to, chosen on the order');
            $table->unsignedBigInteger('order_id')->unique()->comment('orders.order_id; unique, so a retry can never pay twice');
            $table->enum('commission_basis', ['fixed', 'order_amount', 'profit'])->default('fixed')->comment('How the amount was worked out on the order: fixed rupees, or a percent of the amount / profit');
            $table->decimal('base_amount', 12, 2)->nullable()->comment('Percent basis only: subtotal - discount (excl. tax), or that minus cost_total for profit');
            $table->decimal('commission_rate', 5, 2)->nullable()->comment('Percent basis only: percent applied');
            $table->decimal('commission_amount', 12, 2)->comment('Amount owed: as typed (fixed) or base_amount x commission_rate / 100; lowered pro rata by returns');
            $table->enum('status', ['pending', 'payable', 'paid', 'cancelled'])->default('pending')->comment('pending -> payable (order fully paid) -> paid; cancelled on order cancel / full return / removal');
            $table->unsignedBigInteger('payment_id')->nullable()->comment('payments.payment_id of the payout');
            $table->dateTime('created_at')->nullable()->comment('When the row was created');
            $table->dateTime('updated_at')->nullable()->comment('When the row was last changed');
            $audit($table);
            $table->index(['business_id', 'party_id', 'status']);
            $table->foreign(['client_id', 'business_id'])->references(['client_id', 'business_id'])->on('businesses')->restrictOnDelete();
            $table->foreign('party_id')->references('party_id')->on('parties')->restrictOnDelete();
            $table->foreign('order_id')->references('order_id')->on('orders')->restrictOnDelete();
            $table->foreign('payment_id')->references('payment_id')->on('payments')->restrictOnDelete();
        });

        Schema::create('payment_links', function (Blueprint $table) use ($audit) {
            $table->comment("Payment links created on the client's own gateway (Razorpay); the paid webhook records a payment");
            $table->id('payment_link_id')->comment('Primary key');
            $table->unsignedBigInteger('client_id')->comment('clients.client_id');
            $table->unsignedBigInteger('business_id')->comment('businesses.business_id');
            $table->unsignedBigInteger('party_id')->comment('parties.party_id it was sent to');
            $table->unsignedBigInteger('order_id')->nullable()->comment('orders.order_id it collects for; NULL = on-account');
            $table->unsignedBigInteger('client_integration_id')->comment('client_integrations.client_integration_id that created it; its secret, and only its, verifies the webhook');
            $table->string('gateway', 20)->comment('razorpay (a client_integrations provider)');
            $table->string('gateway_link_id', 100)->nullable()->comment('Link id returned by the gateway');
            $table->string('short_url', 255)->nullable()->comment('Link the customer opens');
            $table->decimal('amount', 12, 2)->comment('Amount asked');
            $table->enum('status', ['created', 'paid', 'expired', 'cancelled'])->default('created')->comment('created -> paid (webhook) / expired / cancelled');
            $table->dateTime('expires_at')->nullable()->comment('Link stops working after this');
            $table->unsignedBigInteger('payment_id')->nullable()->comment('payments.payment_id recorded when paid');
            $table->dateTime('created_at')->nullable()->comment('When the row was created');
            $table->dateTime('updated_at')->nullable()->comment('When the row was last changed');
            $audit($table);
            $table->index(['business_id', 'status']);
            $table->index(['business_id', 'order_id']);
            $table->unique(['gateway', 'gateway_link_id']);
            $table->foreign(['client_id', 'business_id'])->references(['client_id', 'business_id'])->on('businesses')->restrictOnDelete();
            $table->foreign('party_id')->references('party_id')->on('parties')->restrictOnDelete();
            $table->foreign('order_id')->references('order_id')->on('orders')->restrictOnDelete();
            $table->foreign('client_integration_id')->references('client_integration_id')->on('client_integrations')->restrictOnDelete();
            $table->foreign('payment_id')->references('payment_id')->on('payments')->restrictOnDelete();
        });

        Schema::create('expenses', function (Blueprint $table) use ($audit) {
            $table->comment('Client expenses, optionally tied to one business; money data');
            $table->id('expense_id')->comment('Primary key');
            $table->unsignedBigInteger('client_id')->comment('clients.client_id');
            $table->unsignedBigInteger('business_id')->nullable()->comment('businesses.business_id; NULL = applies to the whole client');
            $table->enum('expense_type', ['stock', 'salary', 'business', 'other'])->comment('stock / salary / business / other');
            $table->string('expense_category', 50)->nullable()->comment('What it was for (Rent, Electricity, Freight ...); typed, earlier ones offered again');
            $table->unsignedBigInteger('vendor_party_id')->nullable()->comment('parties.party_id paid to (vendor)');
            $table->unsignedBigInteger('employee_user_id')->nullable()->comment('users.user_id of the employee, for a salary');
            $table->decimal('amount', 12, 2)->comment('Expense amount, GST included');
            $table->decimal('tax_amount', 12, 2)->default(0)->comment('GST on the bill (part of amount)');
            $table->date('expense_date')->comment('Date of the expense');
            $table->enum('payment_method', ['cash', 'upi', 'card', 'bank', 'other'])->comment('How it was paid');
            $table->string('remarks', 255)->nullable()->comment('Free-text remarks');
            $table->string('attachment_path', 255)->nullable()->comment('Stored path of the bill photo / PDF on the private disk (never a URL)');
            $table->dateTime('created_at')->nullable()->comment('When the row was created');
            $table->dateTime('updated_at')->nullable()->comment('When the row was last changed');
            $audit($table);
            $table->softDeletesDatetime()->comment('Soft delete: hidden, kept for history');
            $table->index(['business_id', 'expense_date']);
            $table->index(['client_id', 'expense_date']);
            $table->foreign('client_id')->references('client_id')->on('clients')->restrictOnDelete();
            $table->foreign('business_id')->references('business_id')->on('businesses')->restrictOnDelete();
            $table->foreign('vendor_party_id')->references('party_id')->on('parties')->restrictOnDelete();
            $table->foreign('employee_user_id')->references('user_id')->on('users')->restrictOnDelete();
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
        $moduleLog('party', 'Changes to the customers, vendors and referrers of a business: added, details, addresses, deleted', ['business_id' => 'businesses', 'party_id' => 'parties']);
        $moduleLog('purchase', 'Changes to the purchases of a business: drafted, changed, received, cancelled', ['business_id' => 'businesses', 'purchase_id' => 'purchases']);
        $moduleLog('order', 'The timeline of an order: held, changed, confirmed, paid, cancelled; written in the same transaction as the change', ['business_id' => 'businesses', 'order_id' => 'orders']);
        $moduleLog('expense', 'Changes to the expenses of a business: added, changed, deleted', ['business_id' => 'businesses', 'expense_id' => 'expenses']);
        $moduleLog('product', 'Changes to the products of a business: added, price / details changed, barcode, deleted', ['business_id' => 'businesses', 'product_id' => 'products']);
    }

    public function down(): void
    {
        foreach (['z_expense_logs', 'z_order_logs', 'z_purchase_logs', 'z_party_logs', 'z_product_logs', 'z_employee_logs', 'z_department_logs', 'z_business_logs', 'z_client_logs', 'z_application_logs', 'notifications', 'expenses', 'payment_links', 'commissions', 'payments', 'credit_notes', 'invoices', 'order_items', 'orders', 'purchase_items', 'purchases', 'party_addresses', 'parties', 'stock_movements', 'product_batches', 'stocks', 'products', 'categories', 'subscriptions', 'employees', 'client_integrations', 'warehouses', 'business_addresses', 'businesses', 'departments', 'templates', 'clients', 'personal_access_tokens', 'users', 'password_reset_tokens', 'plans', 'countries', 'currencies', 'admins', 'failed_jobs', 'jobs', 'cache_locks', 'cache'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
