<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// The whole application schema in one file, top-down by hierarchy: a table always appears after the tables it points to.
// Rules: DATETIME (never TIMESTAMP, which ends 2038-01-19); every foreign key column ends with the key it points to;
// every table has created_at, updated_at, created_by, updated_by; every column has a comment; emails are lowercase (CHECK).
// Runs on MySQL 8 and PostgreSQL.
return new class extends Migration
{
    public function up(): void
    {
        // Audit columns of super-admin tables: who = admins.admin_id.
        $adminAudit = static function (Blueprint $table): void {
            $table->dateTime('created_at')->nullable()->comment('When the row was created');
            $table->dateTime('updated_at')->nullable()->comment('When the row was last changed');
            $table->foreignId('created_by')->nullable()->comment('admins.admin_id who created the row; NULL for seeders / console')->constrained('admins', 'admin_id')->restrictOnDelete();
            $table->foreignId('updated_by')->nullable()->comment('admins.admin_id who last changed the row')->constrained('admins', 'admin_id')->restrictOnDelete();
        };

        // Audit columns of every other table: who = users.user_id; NULL allowed only where the system or a sign-up creates the row.
        $userAudit = static function (Blueprint $table, bool $createdByRequired = true): void {
            $table->dateTime('created_at')->nullable()->comment('When the row was created');
            $table->dateTime('updated_at')->nullable()->comment('When the row was last changed');
            $createdBy = $table->foreignId('created_by');
            $createdByRequired
                ? $createdBy->comment('users.user_id who created the row')
                : $createdBy->nullable()->comment('users.user_id who created the row; NULL when created by sign-up, the system or an admin');
            $createdBy->constrained('users', 'user_id')->restrictOnDelete();
            $table->foreignId('updated_by')->nullable()->comment('users.user_id who last changed the row')->constrained('users', 'user_id')->restrictOnDelete();
        };

        // ====================================================================================================
        // LEVEL 0 · SUPER ADMIN — owns the platform; audit columns point to admins
        // ====================================================================================================

        // Separate from users on purpose: session login on the web panel only; no API token or sign-up can reach it.
        Schema::create('admins', function (Blueprint $table) use ($adminAudit) {
            $table->comment('Super admin logins for the /admin web panel (created only with php artisan admin:create)');
            $table->id('admin_id')->comment('Primary key');
            $table->string('name', 100)->comment('Full name');
            $table->string('email', 150)->unique()->comment('Login ID; unique, always lowercase');
            $table->string('phone', 20)->nullable()->comment('Mobile number with country code, for SMS one-time codes');
            $table->string('password')->comment('Hashed password');
            $table->boolean('is_active')->default(true)->comment('false = cannot log in');
            $table->dateTime('email_verified_at')->nullable()->comment('When the email was verified (emailed link, or php artisan admin:verify); panel pages refuse access while NULL');
            $adminAudit($table);
        });
        DB::statement('ALTER TABLE admins ADD CONSTRAINT admins_email_lowercase CHECK (MD5(email) = MD5(LOWER(email)))');

        // Browsers / phones an admin enabled push on; the admin panel uses sessions, so these tokens cannot live in oauth_access_tokens.
        Schema::create('admin_devices', function (Blueprint $table) use ($adminAudit) {
            $table->comment('Push-notification devices of super admins (FCM tokens), registered from the admin panel');
            $table->id('admin_device_id')->comment('Primary key');
            $table->foreignId('admin_id')->comment('admins.admin_id owning the device')->constrained('admins', 'admin_id')->restrictOnDelete();
            $table->string('device_token')->unique()->comment('FCM registration token of the browser / phone');
            $table->enum('device_type', ['web', 'android', 'ios'])->default('web')->comment('Kind of device');
            $table->string('device_name', 100)->nullable()->comment('Browser / phone name, e.g. Chrome on Linux');
            $table->dateTime('last_used_at')->nullable()->comment('Last time the token was registered or a push succeeded');
            $adminAudit($table);
        });

        // Separate from password_reset_tokens: an admin and a user may share an email.
        Schema::create('admin_password_reset_tokens', function (Blueprint $table) {
            $table->comment('Password reset tokens of super admins (forgot password on the /admin panel)');
            $table->string('email', 150)->primary()->comment('admins.email the reset link was sent to');
            $table->string('token')->comment('Hashed reset token');
            $table->dateTime('created_at')->nullable()->comment('When the link was issued; expires after 30 minutes');
        });

        // One-time codes of every type (App\Handlers\OtpHandler::TYPES) for admins and users; only a keyed hash of the code is stored.
        Schema::create('otps', function (Blueprint $table) {
            $table->comment('One-time codes (login, verification ...) sent by email or SMS; the code itself is never stored');
            $table->id('otp_id')->comment('Primary key');
            $table->enum('owner_type', ['admin', 'user'])->comment('Whose code: admin = admins.admin_id, user = users.user_id');
            $table->unsignedBigInteger('owner_id')->comment('admins.admin_id or users.user_id, per owner_type');
            $table->string('otp_type', 30)->comment('What the code is for: login, verify_email, verify_phone, reset_password, confirm_action');
            $table->enum('channel', ['email', 'sms'])->comment('Where it was sent');
            $table->char('code_hash', 64)->comment('HMAC-SHA256 of owner + type + code with the app key; the code (4-10 digits, default 6) is never stored');
            $table->unsignedTinyInteger('attempts')->default(0)->comment('Wrong codes entered against this row');
            $table->dateTime('expires_at')->comment('Code stops working after this (5 minutes after sending)');
            $table->dateTime('used_at')->nullable()->comment('When it was used, or voided because another code of the same type was used');
            $table->string('ip_address', 45)->nullable()->comment('IP address that requested it');
            $table->dateTime('created_at')->nullable()->comment('When the code was sent');
            $table->dateTime('updated_at')->nullable()->comment('When the row last changed');
            $table->unsignedBigInteger('created_by')->nullable()->comment('Always NULL: requested by the owner before signing in (owner_type / owner_id say who)');
            $table->unsignedBigInteger('updated_by')->nullable()->comment('Always NULL: changed only by the owner entering a code');
            $table->index(['owner_type', 'owner_id', 'otp_type', 'expires_at']);
            $table->index('created_at');
        });

        Schema::create('system_configs', function (Blueprint $table) use ($adminAudit) {
            $table->comment('Application settings stored in the database, cached in Redis; never secrets');
            $table->id('config_id')->comment('Primary key');
            $table->string('config_key', 100)->unique()->comment('Setting name, e.g. APP_SETTINGS, LOGIN, SUBSCRIPTION');
            $table->jsonb('config_value')->comment('Setting value as JSON');
            $table->string('description')->nullable()->comment('What the setting controls, shown to the admin');
            $table->boolean('is_system')->default(false)->comment('true = core setting the admin cannot delete');
            $adminAudit($table);
        });

        // Crons registered from the admin panel (V3Backend sys_cron_master); the scheduler reads the active rows, so a new cron needs no deploy.
        Schema::create('crons', function (Blueprint $table) use ($adminAudit) {
            $table->comment('Cron registry: an Artisan command + when it runs, with cached run totals (V3 sys_cron_master)');
            $table->id('cron_id')->comment('Primary key');
            $table->string('name', 150)->comment('Readable name shown in the admin panel');
            $table->string('command', 255)->comment('Artisan command with its options (never a shell command), e.g. queue:prune-failed --hours=168');
            $table->enum('frequency', ['daily', 'weekly', 'monthly', 'custom'])->comment('How the schedule is described; details in schedule_config');
            $table->jsonb('schedule_config')->comment('daily {time}, weekly {days[0-6], time}, monthly {days[1-31], time}, custom {expression} (app timezone)');
            $table->boolean('without_overlapping')->default(true)->comment('true = skip a tick while the previous run is still going');
            $table->boolean('run_in_background')->default(true)->comment('true = run as a separate process so other crons are not held up');
            $table->boolean('is_one_time')->default(false)->comment('true = switch itself off after the first run');
            $table->boolean('is_active')->default(true)->comment('false = paused; the scheduler skips it');
            $table->unsignedInteger('total_runs')->default(0)->comment('Number of finished runs');
            $table->unsignedInteger('success_count')->default(0)->comment('Runs that succeeded');
            $table->unsignedInteger('failed_count')->default(0)->comment('Runs that failed');
            $table->decimal('avg_duration_ms', 12, 2)->nullable()->comment('Average run time in milliseconds');
            $table->dateTime('last_run_at')->nullable()->comment('When it last started');
            $table->enum('last_status', ['running', 'success', 'failed', 'stopped'])->nullable()->comment('Outcome of the last run');
            $table->unsignedInteger('last_duration_ms')->nullable()->comment('Duration of the last run in milliseconds');
            $adminAudit($table);
            $table->softDeletesDatetime()->comment('Soft delete: removed from the registry, history kept');
            $table->index('is_active');
        });

        Schema::create('cron_logs', function (Blueprint $table) use ($adminAudit) {
            $table->comment('Every command run, by the schedule or by hand from the admin panel, with output (V3 sys_cron_logs)');
            $table->id('cron_log_id')->comment('Primary key');
            $table->foreignId('cron_id')->nullable()->comment('crons.cron_id; NULL = ad-hoc command run from the admin panel')->constrained('crons', 'cron_id')->nullOnDelete();
            $table->string('command', 255)->comment('Command exactly as it ran');
            $table->enum('trigger_type', ['schedule', 'manual'])->comment('schedule = by the cron, manual = Run from the admin panel');
            $table->enum('status', ['queued', 'running', 'success', 'failed', 'stopped'])->default('queued')->comment('queued (manual, waiting for a worker) -> running -> success / failed; stopped = ended by an admin');
            $table->unsignedInteger('pid')->nullable()->comment('OS process id while a manual run is going, so the admin panel can stop it');
            $table->dateTime('started_at')->nullable()->comment('When it started');
            $table->dateTime('finished_at')->nullable()->comment('When it finished');
            $table->unsignedInteger('duration_ms')->nullable()->comment('Run time in milliseconds');
            $table->decimal('memory_mb', 8, 2)->nullable()->comment('Peak memory of the run process in MB (manual runs)');
            $table->mediumText('output')->nullable()->comment('Console output, last 64 KB');
            $table->text('error_text')->nullable()->comment('Exception message when it failed');
            $adminAudit($table);
            $table->index(['cron_id', 'cron_log_id']);
            $table->index(['status', 'created_at']);
            $table->index('created_at'); // housekeeping retention
        });

        Schema::create('plans', function (Blueprint $table) use ($adminAudit) {
            $table->comment('Subscription plans, bought per business; one row = tier + duration + price (INR)');
            $table->id('plan_id')->comment('Primary key');
            $table->string('plan_name', 50)->comment('Tier name, e.g. Base, Silver, Platinum');
            $table->unsignedTinyInteger('duration_months')->comment('Validity in months: 1, 3, 6, 12, 24 or 48');
            $table->decimal('price', 10, 2)->comment('Price in INR');
            $table->decimal('strike_price', 10, 2)->nullable()->comment('Crossed-out original price shown next to the price');
            $table->unsignedSmallInteger('max_users')->nullable()->comment('Employees allowed in the business; NULL = unlimited');
            $table->unsignedSmallInteger('max_warehouses')->nullable()->comment('Warehouses allowed in the business; NULL = unlimited');
            $table->jsonb('features')->nullable()->comment('Any other limit / switch as JSON, e.g. {"sms_per_month": 500}');
            $table->boolean('is_active')->default(true)->comment('false = hidden from sale');
            $table->unsignedTinyInteger('sort_order')->default(0)->comment('Display order on the pricing page');
            $adminAudit($table);
            $table->unique(['plan_name', 'duration_months']);
        });

        // ====================================================================================================
        // LEVEL 1 · USER → CLIENT — a person (users) owns one paying account (clients)
        // ====================================================================================================

        Schema::create('users', function (Blueprint $table) use ($userAudit) {
            $table->comment('One login per person: owns a client account (clients.owner_user_id) and/or works in businesses (business_users)');
            $table->id('user_id')->comment('Primary key');
            $table->string('name', 100)->comment('Full name');
            $table->string('email', 150)->unique()->comment('Login ID; required, unique, always lowercase');
            $table->string('phone', 20)->nullable()->comment('Mobile number for contact, SMS and WhatsApp');
            $table->date('date_of_birth')->nullable()->comment('Birthday, for greetings and offers');
            $table->enum('gender', ['male', 'female', 'other'])->nullable()->comment('Gender');
            $table->date('anniversary_date')->nullable()->comment('Anniversary, for greetings and offers');
            $table->string('password')->comment('Hashed password; the plain password is never stored');
            $table->string('referral_code', 10)->unique()->comment('Auto-generated 10-character code this user shares to refer others');
            $table->foreignId('referrer_user_id')->nullable()->comment('users.user_id whose referral code was used at sign-up')->constrained('users', 'user_id')->restrictOnDelete();
            $table->boolean('is_active')->default(true)->comment('false = blocked from logging in');
            $table->dateTime('email_verified_at')->nullable()->comment('When the email was verified; client/employee APIs refuse access while NULL');
            $userAudit($table, createdByRequired: false);
            $table->softDeletesDatetime()->comment('Soft delete: hidden, kept for history');
        });
        DB::statement('ALTER TABLE users ADD CONSTRAINT users_email_lowercase CHECK (MD5(email) = MD5(LOWER(email)))');

        Schema::create('clients', function (Blueprint $table) use ($userAudit) {
            $table->comment('The paying account (tenant); one per user; owns businesses');
            $table->id('client_id')->comment('Primary key');
            $table->foreignId('owner_user_id')->unique()->comment('users.user_id owning this account; unique, so one account per user (stops repeated free trials)')->constrained('users', 'user_id')->restrictOnDelete();
            $table->string('name', 150)->comment('Account / company name');
            $table->string('gstin', 15)->nullable()->comment('GST number, printed on the platform subscription invoice');
            $table->string('address_line1', 191)->nullable()->comment('Billing address: building, street');
            $table->string('address_line2', 191)->nullable()->comment('Billing address: area, landmark');
            $table->string('city', 100)->nullable()->comment('Billing address: city');
            $table->char('state_code', 2)->nullable()->comment('GST state code (e.g. 09 = Uttar Pradesh)');
            $table->string('pincode', 10)->nullable()->comment('PIN code');
            $table->char('country_code', 2)->default('IN')->comment('ISO country code');
            $table->enum('status', ['active', 'suspended'])->default('active')->comment('suspended = blocked by the super admin');
            $table->boolean('trial_used')->default(false)->comment('true once the one free trial has been given (first business)');
            $userAudit($table, createdByRequired: false);
            $table->softDeletesDatetime()->comment('Soft delete: hidden, kept for history');
        });

        // ====================================================================================================
        // LEVEL 2 · BUSINESS — a client's shops, each with its own subscription, contracts, addresses, warehouses and employees
        // ====================================================================================================

        Schema::create('businesses', function (Blueprint $table) use ($userAudit) {
            $table->comment('A client\'s shops; each business has its own subscription');
            $table->id('business_id')->comment('Primary key');
            $table->foreignId('client_id')->comment('clients.client_id owning the business')->constrained('clients', 'client_id')->restrictOnDelete();
            $table->string('name', 150)->comment('Business / shop name');
            $table->string('business_type', 30)->comment('Kind of business (pharmacy, general, electrical, furniture, cafe, other); drives defaults');
            $table->string('email', 150)->nullable()->comment('Default business email, always lowercase');
            $table->string('phone', 20)->nullable()->comment('Default business phone');
            $table->string('gstin', 15)->nullable()->comment('Business GST number, printed on tax invoices');
            $table->date('started_on')->nullable()->comment('When the business started');
            $table->dateTime('subscription_ends_at')->nullable()->comment('End of the current subscription period; copied from subscriptions for a fast check');
            $table->jsonb('settings')->nullable()->comment('JSON options: prices_include_tax, allow_negative_stock, invoice footer, logo path ...');
            $table->boolean('is_active')->default(true)->comment('false = business switched off');
            $userAudit($table);
            $table->softDeletesDatetime()->comment('Soft delete: hidden, kept for history');
        });
        DB::statement('ALTER TABLE businesses ADD CONSTRAINT businesses_email_lowercase CHECK (MD5(email) = MD5(LOWER(email)))');

        Schema::create('subscription_payments', function (Blueprint $table) use ($userAudit) {
            $table->comment('Gateway payments for a business subscription; always paid in full');
            $table->id('subscription_payment_id')->comment('Primary key');
            $table->foreignId('client_id')->comment('clients.client_id paying')->constrained('clients', 'client_id')->restrictOnDelete();
            $table->foreignId('business_id')->comment('businesses.business_id the plan is bought for')->constrained('businesses', 'business_id')->restrictOnDelete();
            $table->foreignId('plan_id')->comment('plans.plan_id bought')->constrained('plans', 'plan_id')->restrictOnDelete();
            $table->string('gateway', 20)->comment('Payment gateway: razorpay, paypal (later phonepe, paytm)');
            $table->string('gateway_order_id', 100)->comment('Order ID created at the gateway');
            $table->string('gateway_payment_id', 100)->nullable()->comment('Payment ID returned by the gateway on success');
            $table->decimal('amount', 10, 2)->comment('Amount charged');
            $table->char('currency', 3)->default('INR')->comment('ISO currency code');
            $table->enum('payment_status', ['created', 'paid', 'failed', 'refunded'])->default('created')->comment('created -> paid / failed; refunded later if returned');
            $table->jsonb('gateway_response')->nullable()->comment('Last verified gateway payload, kept as proof');
            $userAudit($table, createdByRequired: false);
            $table->unique(['gateway', 'gateway_order_id']);
        });

        Schema::create('subscriptions', function (Blueprint $table) use ($userAudit) {
            $table->comment('Subscription periods of a business: trial, purchase, renewal');
            $table->id('subscription_id')->comment('Primary key');
            $table->foreignId('client_id')->comment('clients.client_id')->constrained('clients', 'client_id')->restrictOnDelete();
            $table->foreignId('business_id')->comment('businesses.business_id subscribed')->constrained('businesses', 'business_id')->restrictOnDelete();
            $table->foreignId('plan_id')->comment('plans.plan_id whose limits apply (the trial uses the plan set in the SUBSCRIPTION config)')->constrained('plans', 'plan_id')->restrictOnDelete();
            $table->foreignId('subscription_payment_id')->nullable()->comment('subscription_payments.subscription_payment_id that paid it; NULL for the free trial')->constrained('subscription_payments', 'subscription_payment_id')->restrictOnDelete();
            $table->enum('subscription_status', ['trial', 'active', 'expired', 'cancelled'])->comment('trial / active / expired / cancelled');
            $table->dateTime('starts_at')->comment('Period start; a renewal starts at the previous ends_at, so no paid days are lost');
            $table->dateTime('ends_at')->comment('Period end');
            $table->decimal('amount_paid', 10, 2)->default(0)->comment('Amount paid for this period (plan prices can change later)');
            $userAudit($table, createdByRequired: false);
            $table->index(['business_id', 'ends_at']);
        });

        Schema::create('business_contracts', function (Blueprint $table) use ($userAudit) {
            $table->comment('Optional signed contracts of a business; any number per business');
            $table->id('business_contract_id')->comment('Primary key');
            $table->foreignId('client_id')->comment('clients.client_id')->constrained('clients', 'client_id')->restrictOnDelete();
            $table->foreignId('business_id')->comment('businesses.business_id the contract belongs to')->constrained('businesses', 'business_id')->restrictOnDelete();
            $table->string('contract_title', 150)->comment('What the contract is, e.g. Service agreement 2026');
            $table->string('contract_file_path')->comment('Stored path of the contract PDF (private file, never a URL)');
            $table->date('signed_on')->nullable()->comment('Date it was signed; NULL = not signed yet');
            $table->date('valid_until')->nullable()->comment('Expiry date, if any');
            $userAudit($table);
        });

        Schema::create('business_addresses', function (Blueprint $table) use ($userAudit) {
            $table->comment('Billing and delivery addresses of a business, each with its own contact email and phone');
            $table->id('business_address_id')->comment('Primary key');
            $table->foreignId('client_id')->comment('clients.client_id')->constrained('clients', 'client_id')->restrictOnDelete();
            $table->foreignId('business_id')->comment('businesses.business_id')->constrained('businesses', 'business_id')->restrictOnDelete();
            $table->enum('address_type', ['billing', 'delivery'])->comment('billing or delivery address');
            $table->string('contact_email', 150)->nullable()->comment('Email for this address, always lowercase; falls back to businesses.email');
            $table->string('contact_phone', 20)->nullable()->comment('Phone for this address; falls back to businesses.phone');
            $table->string('address_line1', 191)->comment('Building, street');
            $table->string('address_line2', 191)->nullable()->comment('Area, landmark');
            $table->string('city', 100)->comment('City');
            $table->char('state_code', 2)->nullable()->comment('GST state code: same state = CGST+SGST, other state = IGST');
            $table->string('pincode', 10)->nullable()->comment('PIN code');
            $table->char('country_code', 2)->default('IN')->comment('ISO country code');
            $table->boolean('is_default')->default(false)->comment('Default address of its type');
            $userAudit($table);
            $table->index(['business_id', 'address_type']);
        });
        DB::statement('ALTER TABLE business_addresses ADD CONSTRAINT business_addresses_contact_email_lowercase CHECK (MD5(contact_email) = MD5(LOWER(contact_email)))');

        Schema::create('warehouses', function (Blueprint $table) use ($userAudit) {
            $table->comment('Stock locations (shop counter, godowns) of a business; "Main" is created with every business');
            $table->id('warehouse_id')->comment('Primary key');
            $table->foreignId('client_id')->comment('clients.client_id')->constrained('clients', 'client_id')->restrictOnDelete();
            $table->foreignId('business_id')->comment('businesses.business_id')->constrained('businesses', 'business_id')->restrictOnDelete();
            $table->string('name', 100)->comment('Warehouse name, e.g. Shop counter, Godown Sector 5');
            $table->string('address_line1', 191)->nullable()->comment('Building, street');
            $table->string('address_line2', 191)->nullable()->comment('Area, landmark');
            $table->string('city', 100)->nullable()->comment('City');
            $table->char('state_code', 2)->nullable()->comment('GST state code');
            $table->string('pincode', 10)->nullable()->comment('PIN code');
            $table->boolean('is_default')->default(false)->comment('Default warehouse used when none is chosen');
            $table->boolean('is_active')->default(true)->comment('false = warehouse switched off');
            $userAudit($table);
            $table->softDeletesDatetime()->comment('Soft delete: hidden, kept for history');
            $table->unique(['business_id', 'name']);
        });

        Schema::create('business_users', function (Blueprint $table) use ($userAudit) {
            $table->comment('Employees of a business; one user can work in many businesses, with a role in each');
            $table->id('business_user_id')->comment('Primary key');
            $table->foreignId('business_id')->comment('businesses.business_id')->constrained('businesses', 'business_id')->restrictOnDelete();
            $table->foreignId('user_id')->comment('users.user_id of the employee')->constrained('users', 'user_id')->restrictOnDelete();
            $table->enum('role', ['admin', 'manager', 'staff'])->comment('Role in this business');
            $userAudit($table);
            $table->unique(['business_id', 'user_id']);
        });

        // ====================================================================================================
        // LEVEL 3 · CATALOGUE & STOCK — products of a business, stock held per warehouse
        // ====================================================================================================

        Schema::create('categories', function (Blueprint $table) use ($userAudit) {
            $table->comment('Product categories of a business');
            $table->id('category_id')->comment('Primary key');
            $table->foreignId('client_id')->comment('clients.client_id')->constrained('clients', 'client_id')->restrictOnDelete();
            $table->foreignId('business_id')->comment('businesses.business_id')->constrained('businesses', 'business_id')->restrictOnDelete();
            $table->string('name', 100)->comment('Category name, unique within the business');
            $userAudit($table);
            $table->unique(['business_id', 'name']);
        });

        Schema::create('products', function (Blueprint $table) use ($userAudit) {
            $table->comment('Product catalogue of a business');
            $table->id('product_id')->comment('Primary key');
            $table->foreignId('client_id')->comment('clients.client_id')->constrained('clients', 'client_id')->restrictOnDelete();
            $table->foreignId('business_id')->comment('businesses.business_id')->constrained('businesses', 'business_id')->restrictOnDelete();
            $table->foreignId('category_id')->nullable()->comment('categories.category_id')->constrained('categories', 'category_id')->restrictOnDelete();
            $table->string('name', 150)->comment('Product name');
            $table->string('sku', 50)->nullable()->comment('The business\'s own product code, unique within the business; cleared on delete so it can be reused');
            $table->string('barcode', 50)->nullable()->comment('Barcode for scanning at billing');
            $table->string('hsn_code', 10)->nullable()->comment('GST HSN code printed on invoices');
            $table->string('unit', 10)->comment('Unit of measure: pcs, kg, ltr, strip, box ...');
            $table->decimal('cost_price', 12, 2)->default(0)->comment('Real cost: weighted average of landed costs, updated on every purchase receipt');
            $table->decimal('sale_price', 12, 2)->default(0)->comment('Selling price');
            $table->decimal('mrp', 12, 2)->nullable()->comment('Maximum retail price');
            $table->decimal('tax_rate', 5, 2)->default(0)->comment('GST percent (0, 5, 12, 18, 28)');
            $table->decimal('total_stock_quantity', 12, 3)->default(0)->comment('Stock across all warehouses (sum of stocks.quantity), kept in sync in the same transaction');
            $table->boolean('track_batch')->default(false)->comment('true = batch number and expiry tracked (medicines)');
            $table->boolean('is_active')->default(true)->comment('false = hidden from billing');
            $userAudit($table);
            $table->softDeletesDatetime()->comment('Soft delete: hidden, kept for history');
            $table->index(['business_id', 'name']);
            $table->unique(['business_id', 'sku']);
            $table->index(['business_id', 'barcode']);
        });

        Schema::create('stocks', function (Blueprint $table) use ($userAudit) {
            $table->comment('Stock of each product in each warehouse; one row per warehouse x product, created when the product is registered');
            $table->id('stock_id')->comment('Primary key');
            $table->foreignId('client_id')->comment('clients.client_id')->constrained('clients', 'client_id')->restrictOnDelete();
            $table->foreignId('business_id')->comment('businesses.business_id')->constrained('businesses', 'business_id')->restrictOnDelete();
            $table->foreignId('warehouse_id')->comment('warehouses.warehouse_id')->constrained('warehouses', 'warehouse_id')->restrictOnDelete();
            $table->foreignId('product_id')->comment('products.product_id')->constrained('products', 'product_id')->restrictOnDelete();
            $table->decimal('quantity', 12, 3)->default(0)->comment('Quantity on hand in this warehouse');
            $table->decimal('low_stock_quantity', 12, 3)->default(0)->comment('Warning level for this warehouse');
            $table->boolean('is_low_stock')->storedAs('quantity <= low_stock_quantity')->comment('Calculated by the database: quantity <= low_stock_quantity');
            $userAudit($table);
            $table->unique(['warehouse_id', 'product_id']);
            $table->index('product_id');
            $table->index(['business_id', 'is_low_stock']);
        });

        Schema::create('product_batches', function (Blueprint $table) use ($userAudit) {
            $table->comment('Batches with expiry and exact cost, for products with track_batch = true; one batch can be split across warehouses');
            $table->id('batch_id')->comment('Primary key');
            $table->foreignId('business_id')->comment('businesses.business_id')->constrained('businesses', 'business_id')->restrictOnDelete();
            $table->foreignId('warehouse_id')->comment('warehouses.warehouse_id holding this part of the batch')->constrained('warehouses', 'warehouse_id')->restrictOnDelete();
            $table->foreignId('product_id')->comment('products.product_id')->constrained('products', 'product_id')->restrictOnDelete();
            $table->string('batch_number', 50)->comment('Batch number printed on the pack');
            $table->date('expiry_date')->nullable()->comment('Expiry date, for the expiring-soon warning');
            $table->decimal('quantity', 12, 3)->default(0)->comment('Quantity of this batch in this warehouse');
            $table->decimal('unit_cost', 12, 2)->default(0)->comment('Exact landed cost of one unit of this batch');
            $table->decimal('mrp', 12, 2)->nullable()->comment('MRP of this batch (can differ between batches)');
            $userAudit($table);
            $table->unique(['product_id', 'warehouse_id', 'batch_number']);
            $table->index(['business_id', 'expiry_date']);
        });

        Schema::create('stock_movements', function (Blueprint $table) use ($userAudit) {
            $table->comment('Ledger of every stock in / out per warehouse; rows are never edited');
            $table->id('stock_movement_id')->comment('Primary key');
            $table->foreignId('client_id')->comment('clients.client_id')->constrained('clients', 'client_id')->restrictOnDelete();
            $table->foreignId('business_id')->comment('businesses.business_id')->constrained('businesses', 'business_id')->restrictOnDelete();
            $table->foreignId('warehouse_id')->comment('warehouses.warehouse_id where stock moved')->constrained('warehouses', 'warehouse_id')->restrictOnDelete();
            $table->foreignId('product_id')->comment('products.product_id')->constrained('products', 'product_id')->restrictOnDelete();
            $table->foreignId('batch_id')->nullable()->comment('product_batches.batch_id, for batch-tracked products')->constrained('product_batches', 'batch_id')->restrictOnDelete();
            $table->enum('movement_type', ['opening', 'purchase', 'sale', 'purchase_return', 'sale_return', 'adjustment', 'transfer_out', 'transfer_in'])
                ->comment('Why stock moved; a warehouse-to-warehouse move is a transfer_out + transfer_in pair');
            $table->decimal('quantity', 12, 3)->comment('Signed quantity: + in, - out');
            $table->decimal('balance_quantity', 12, 3)->comment('Stock in this warehouse after this movement');
            $table->decimal('unit_cost', 12, 2)->comment('Cost of one unit in this movement, for stock valuation');
            $table->string('reference_type', 20)->nullable()->comment('Document that caused it: order, purchase, stock_movement (transfer pair)');
            $table->unsignedBigInteger('reference_id')->nullable()->comment('ID of that document');
            $table->string('remarks')->nullable()->comment('Reason, e.g. damaged in transit');
            $userAudit($table);
            $table->index(['business_id', 'product_id', 'created_at']);
        });

        // ====================================================================================================
        // LEVEL 4 · TRADE — parties, buying, selling, invoices, money, commissions, expenses
        // ====================================================================================================

        Schema::create('parties', function (Blueprint $table) use ($userAudit) {
            $table->comment('Customers, suppliers and referrers of a business in one table; one party can hold several roles');
            $table->id('party_id')->comment('Primary key');
            $table->foreignId('client_id')->comment('clients.client_id')->constrained('clients', 'client_id')->restrictOnDelete();
            $table->foreignId('business_id')->comment('businesses.business_id')->constrained('businesses', 'business_id')->restrictOnDelete();
            $table->boolean('is_customer')->default(false)->comment('true = buys from the business');
            $table->boolean('is_supplier')->default(false)->comment('true = sells to the business');
            $table->boolean('is_referrer')->default(false)->comment('true = brings customers for a commission (e.g. an electrician)');
            $table->string('name', 150)->comment('Party name');
            $table->string('phone', 20)->nullable()->comment('Phone');
            $table->string('email', 150)->nullable()->comment('Email, always lowercase');
            $table->string('gstin', 15)->nullable()->comment('GST number of the party');
            $table->string('address_line1', 191)->nullable()->comment('Address: building, street');
            $table->string('address_line2', 191)->nullable()->comment('Address: area, landmark');
            $table->string('city', 100)->nullable()->comment('City');
            $table->char('state_code', 2)->nullable()->comment('GST state code: decides CGST+SGST or IGST');
            $table->string('pincode', 10)->nullable()->comment('PIN code');
            $table->char('country_code', 2)->default('IN')->comment('ISO country code; non-IN = export');
            $table->decimal('balance_amount', 12, 2)->default(0)->comment('Running dues (khata): + party owes the business, - business owes the party');
            $table->decimal('commission_rate', 5, 2)->nullable()->comment('Referrer default commission percent of the order amount');
            $userAudit($table);
            $table->softDeletesDatetime()->comment('Soft delete: hidden, kept for history');
            $table->index(['business_id', 'name']);
            $table->index(['business_id', 'phone']);
        });
        DB::statement('ALTER TABLE parties ADD CONSTRAINT parties_email_lowercase CHECK (MD5(email) = MD5(LOWER(email)))');

        Schema::create('purchases', function (Blueprint $table) use ($userAudit) {
            $table->comment('Purchases from suppliers (procurement) and purchase returns');
            $table->id('purchase_id')->comment('Primary key');
            $table->foreignId('client_id')->comment('clients.client_id')->constrained('clients', 'client_id')->restrictOnDelete();
            $table->foreignId('business_id')->comment('businesses.business_id')->constrained('businesses', 'business_id')->restrictOnDelete();
            $table->foreignId('supplier_party_id')->comment('parties.party_id of the supplier')->constrained('parties', 'party_id')->restrictOnDelete();
            $table->foreignId('warehouse_id')->comment('warehouses.warehouse_id receiving the goods')->constrained('warehouses', 'warehouse_id')->restrictOnDelete();
            $table->enum('purchase_type', ['purchase', 'return'])->default('purchase')->comment('purchase or a return to the supplier');
            $table->foreignId('parent_purchase_id')->nullable()->comment('purchases.purchase_id this return belongs to')->constrained('purchases', 'purchase_id')->restrictOnDelete();
            $table->string('purchase_no', 30)->comment('Purchase number, per business per financial year');
            $table->string('supplier_invoice_no', 50)->nullable()->comment('The supplier\'s own bill number');
            $table->date('purchase_date')->comment('Purchase date');
            $table->enum('status', ['draft', 'ordered', 'received', 'cancelled'])->default('draft')->comment('draft -> ordered -> received (stock comes in) / cancelled');
            $table->jsonb('party_info')->nullable()->comment('Supplier details frozen when ordered (name, phone, gstin, address)');
            $table->jsonb('business_info')->nullable()->comment('Own business details frozen when ordered (name, gstin, address)');
            $table->decimal('subtotal', 12, 2)->default(0)->comment('Sum of line totals before discount and tax');
            $table->decimal('discount_amount', 12, 2)->default(0)->comment('Discount on the whole purchase');
            $table->decimal('other_charges_amount', 12, 2)->default(0)->comment('Freight, loading etc.; spread into each line\'s landed cost');
            $table->decimal('tax_total', 12, 2)->default(0)->comment('Total GST');
            $table->decimal('grand_total', 12, 2)->default(0)->comment('Amount payable to the supplier');
            $table->decimal('paid_amount', 12, 2)->default(0)->comment('Paid so far (sum of payments)');
            $table->enum('payment_status', ['unpaid', 'partial', 'paid'])->default('unpaid')->comment('unpaid / partial / paid');
            $table->string('remarks')->nullable()->comment('Free-text remarks');
            $userAudit($table);
            $table->unique(['business_id', 'purchase_no']);
            $table->index(['business_id', 'purchase_date']);
            $table->index(['business_id', 'supplier_party_id']);
        });

        Schema::create('purchase_items', function (Blueprint $table) use ($userAudit) {
            $table->comment('Lines of a purchase');
            $table->id('purchase_item_id')->comment('Primary key');
            $table->foreignId('purchase_id')->comment('purchases.purchase_id')->constrained('purchases', 'purchase_id')->cascadeOnDelete();
            $table->foreignId('product_id')->comment('products.product_id')->constrained('products', 'product_id')->restrictOnDelete();
            $table->string('batch_number', 50)->nullable()->comment('Batch number, for batch-tracked products');
            $table->date('expiry_date')->nullable()->comment('Batch expiry date');
            $table->decimal('quantity', 12, 3)->comment('Quantity bought');
            $table->decimal('unit_price', 12, 2)->comment('Price per unit from the supplier');
            $table->decimal('tax_rate', 5, 2)->default(0)->comment('GST percent');
            $table->decimal('tax_amount', 12, 2)->default(0)->comment('GST on this line');
            $table->decimal('line_total', 12, 2)->comment('quantity x unit_price');
            $table->decimal('landed_cost', 12, 2)->default(0)->comment('Real cost of one unit incl. its share of other charges; feeds products.cost_price');
            $userAudit($table);
        });

        Schema::create('orders', function (Blueprint $table) use ($userAudit) {
            $table->comment('Sales (and quotations as draft) and sale returns; payment can be taken later, in full or in parts');
            $table->id('order_id')->comment('Primary key');
            $table->foreignId('client_id')->comment('clients.client_id')->constrained('clients', 'client_id')->restrictOnDelete();
            $table->foreignId('business_id')->comment('businesses.business_id')->constrained('businesses', 'business_id')->restrictOnDelete();
            $table->foreignId('customer_party_id')->nullable()->comment('parties.party_id of the customer; NULL = walk-in')->constrained('parties', 'party_id')->restrictOnDelete();
            $table->foreignId('referrer_party_id')->nullable()->comment('parties.party_id who referred this sale (earns commission)')->constrained('parties', 'party_id')->restrictOnDelete();
            $table->foreignId('warehouse_id')->comment('warehouses.warehouse_id the goods leave from')->constrained('warehouses', 'warehouse_id')->restrictOnDelete();
            $table->enum('order_type', ['sale', 'return'])->default('sale')->comment('sale or a return from the customer');
            $table->foreignId('parent_order_id')->nullable()->comment('orders.order_id this return belongs to')->constrained('orders', 'order_id')->restrictOnDelete();
            $table->string('order_no', 30)->comment('Order number, per business per financial year');
            $table->date('order_date')->comment('Order date');
            $table->enum('status', ['draft', 'confirmed', 'cancelled'])->default('draft')->comment('draft (quotation) -> confirmed (stock goes out) / cancelled');
            $table->enum('payment_status', ['unpaid', 'partial', 'paid'])->default('unpaid')->comment('unpaid / partial / paid; paid makes the commission payable');
            $table->jsonb('party_info')->nullable()->comment('Customer details frozen at confirm (name, phone, gstin, billing + delivery address); NULL = walk-in');
            $table->jsonb('business_info')->nullable()->comment('Own business details frozen at confirm; invoices print from these, never from live rows');
            $table->decimal('subtotal', 12, 2)->default(0)->comment('Sum of line totals before order discount and tax');
            $table->decimal('discount_amount', 12, 2)->default(0)->comment('Discount on the whole order');
            $table->decimal('tax_total', 12, 2)->default(0)->comment('Total GST');
            $table->decimal('round_off_amount', 12, 2)->default(0)->comment('Rounding to the nearest rupee');
            $table->decimal('grand_total', 12, 2)->default(0)->comment('Amount payable by the customer');
            $table->decimal('paid_amount', 12, 2)->default(0)->comment('Received so far (sum of payments)');
            $table->decimal('cost_total', 12, 2)->default(0)->comment('Total cost of goods sold; margin = subtotal - discount_amount - cost_total');
            $table->decimal('commission_total', 12, 2)->default(0)->comment('Referrer commission on this order');
            $table->string('remarks')->nullable()->comment('Free-text remarks');
            $userAudit($table);
            $table->unique(['business_id', 'order_no']);
            $table->index(['business_id', 'order_date']);
            $table->index(['business_id', 'customer_party_id']);
            $table->index(['business_id', 'referrer_party_id']);
            $table->index(['business_id', 'created_by']);
            $table->index(['client_id', 'order_date']);
        });

        Schema::create('order_items', function (Blueprint $table) use ($userAudit) {
            $table->comment('Lines of an order');
            $table->id('order_item_id')->comment('Primary key');
            $table->foreignId('order_id')->comment('orders.order_id')->constrained('orders', 'order_id')->cascadeOnDelete();
            $table->foreignId('product_id')->comment('products.product_id')->constrained('products', 'product_id')->restrictOnDelete();
            $table->foreignId('batch_id')->nullable()->comment('product_batches.batch_id sold from')->constrained('product_batches', 'batch_id')->restrictOnDelete();
            $table->string('product_name', 150)->comment('Product name frozen at sale');
            $table->string('hsn_code', 10)->nullable()->comment('HSN code frozen at sale');
            $table->string('unit', 10)->comment('Unit frozen at sale');
            $table->decimal('quantity', 12, 3)->comment('Quantity sold');
            $table->decimal('unit_price', 12, 2)->comment('Selling price per unit');
            $table->decimal('discount_amount', 12, 2)->default(0)->comment('Discount on this line');
            $table->decimal('tax_rate', 5, 2)->default(0)->comment('GST percent');
            $table->decimal('tax_amount', 12, 2)->default(0)->comment('GST on this line');
            $table->decimal('line_total', 12, 2)->comment('quantity x unit_price - discount_amount');
            $table->decimal('unit_cost', 12, 2)->default(0)->comment('Cost of one unit at the moment of sale, for margin');
            $userAudit($table);
        });

        Schema::create('invoices', function (Blueprint $table) use ($userAudit) {
            $table->comment('Tax and commercial (export) invoices of an order; details come from the order snapshot');
            $table->id('invoice_id')->comment('Primary key');
            $table->foreignId('client_id')->comment('clients.client_id')->constrained('clients', 'client_id')->restrictOnDelete();
            $table->foreignId('business_id')->comment('businesses.business_id')->constrained('businesses', 'business_id')->restrictOnDelete();
            $table->foreignId('order_id')->comment('orders.order_id invoiced')->constrained('orders', 'order_id')->restrictOnDelete();
            $table->enum('invoice_type', ['tax', 'commercial'])->comment('tax (GST invoice) or commercial (export)');
            $table->string('invoice_no', 30)->comment('Invoice number, per business per type per financial year');
            $table->date('invoice_date')->comment('Invoice date');
            $table->char('currency', 3)->default('INR')->comment('Invoice currency');
            $table->decimal('exchange_rate', 12, 6)->nullable()->comment('INR per unit of a foreign currency (commercial invoices)');
            $table->decimal('grand_total', 12, 2)->comment('Invoice amount');
            $table->jsonb('export_details')->nullable()->comment('Export details as JSON: incoterms, ports, country of origin, weights');
            $table->string('file_path')->nullable()->comment('Stored path of the generated PDF (never a URL)');
            $userAudit($table);
            $table->unique(['business_id', 'invoice_type', 'invoice_no']);
        });

        Schema::create('payments', function (Blueprint $table) use ($userAudit) {
            $table->comment('Money received from customers and paid to suppliers / referrers; several part payments per order or purchase allowed');
            $table->id('payment_id')->comment('Primary key');
            $table->foreignId('client_id')->comment('clients.client_id')->constrained('clients', 'client_id')->restrictOnDelete();
            $table->foreignId('business_id')->comment('businesses.business_id')->constrained('businesses', 'business_id')->restrictOnDelete();
            $table->foreignId('party_id')->nullable()->comment('parties.party_id who paid or was paid')->constrained('parties', 'party_id')->restrictOnDelete();
            $table->enum('payment_direction', ['received', 'paid'])->comment('received = money in, paid = money out');
            $table->enum('reference_type', ['order', 'purchase', 'commission'])->nullable()->comment('What it settles; NULL = advance / on-account');
            $table->unsignedBigInteger('reference_id')->nullable()->comment('order_id, purchase_id or commission_id it settles');
            $table->decimal('amount', 12, 2)->comment('Amount of this payment (can be a part payment)');
            $table->enum('payment_method', ['cash', 'upi', 'card', 'bank', 'other'])->comment('How it was paid');
            $table->string('transaction_reference', 100)->nullable()->comment('UTR / cheque / card reference number');
            $table->date('payment_date')->comment('Date of payment');
            $table->string('remarks')->nullable()->comment('Free-text remarks');
            $userAudit($table);
            $table->index(['business_id', 'payment_date']);
            $table->index(['business_id', 'party_id']);
            $table->index(['reference_type', 'reference_id']);
        });

        Schema::create('commissions', function (Blueprint $table) use ($userAudit) {
            $table->comment('Referrer commission on an order: percent of the order amount, payable once the order is fully paid');
            $table->id('commission_id')->comment('Primary key');
            $table->foreignId('client_id')->comment('clients.client_id')->constrained('clients', 'client_id')->restrictOnDelete();
            $table->foreignId('business_id')->comment('businesses.business_id')->constrained('businesses', 'business_id')->restrictOnDelete();
            $table->foreignId('referrer_party_id')->comment('parties.party_id of the referrer')->constrained('parties', 'party_id')->restrictOnDelete();
            $table->foreignId('order_id')->unique()->comment('orders.order_id; unique, so a retry can never pay twice')->constrained('orders', 'order_id')->restrictOnDelete();
            $table->decimal('order_amount', 12, 2)->comment('Order amount the percent applies to (subtotal - discount, excluding tax)');
            $table->decimal('commission_rate', 5, 2)->comment('Percent applied');
            $table->decimal('commission_amount', 12, 2)->comment('order_amount x commission_rate / 100');
            $table->enum('status', ['pending', 'payable', 'paid', 'cancelled'])->default('pending')->comment('pending -> payable (order fully paid) -> paid; cancelled on order cancel / return');
            $table->foreignId('payment_id')->nullable()->comment('payments.payment_id of the payout')->constrained('payments', 'payment_id')->restrictOnDelete();
            $userAudit($table);
            $table->index(['business_id', 'referrer_party_id', 'status']);
        });

        Schema::create('expenses', function (Blueprint $table) use ($userAudit) {
            $table->comment('Client expenses, optionally tied to one business');
            $table->id('expense_id')->comment('Primary key');
            $table->foreignId('client_id')->comment('clients.client_id')->constrained('clients', 'client_id')->restrictOnDelete();
            $table->foreignId('business_id')->nullable()->comment('businesses.business_id; NULL = applies to the whole client')->constrained('businesses', 'business_id')->restrictOnDelete();
            $table->enum('expense_type', ['stock', 'salary', 'business', 'other'])->comment('stock / salary / business / other');
            $table->foreignId('vendor_party_id')->nullable()->comment('parties.party_id paid to (vendor)')->constrained('parties', 'party_id')->restrictOnDelete();
            $table->foreignId('employee_user_id')->nullable()->comment('users.user_id of the employee, for a salary')->constrained('users', 'user_id')->restrictOnDelete();
            $table->decimal('amount', 12, 2)->comment('Expense amount');
            $table->decimal('tax_amount', 12, 2)->default(0)->comment('GST on the bill');
            $table->date('expense_date')->comment('Date of the expense');
            $table->enum('payment_method', ['cash', 'upi', 'card', 'bank', 'other'])->comment('How it was paid');
            $table->string('remarks')->nullable()->comment('Free-text remarks');
            $table->string('attachment_path')->nullable()->comment('Stored path of the bill photo / PDF');
            $userAudit($table);
            $table->softDeletesDatetime()->comment('Soft delete: hidden, kept for history');
            $table->index(['client_id', 'expense_date']);
            $table->index(['business_id', 'expense_date']);
        });

        // ====================================================================================================
        // LEVEL 5 · LOGS — audit trail and notifications (no foreign keys except audit columns)
        // ====================================================================================================

        Schema::create('z_application_log', function (Blueprint $table) use ($userAudit) {
            $table->comment('Application-level audit trail: every important change, by a user or an admin');
            $table->id('application_log_id')->comment('Primary key');
            $table->unsignedBigInteger('client_id')->nullable()->comment('clients.client_id where it happened');
            $table->unsignedBigInteger('business_id')->nullable()->comment('businesses.business_id where it happened');
            $table->unsignedBigInteger('admin_id')->nullable()->comment('admins.admin_id when a super admin did it (created_by is then NULL)');
            $table->string('module_name', 30)->comment('Area changed: order, product, plan, system_config, login ...');
            $table->unsignedBigInteger('record_id')->nullable()->comment('Primary key of the changed record');
            $table->string('action', 30)->comment('created / updated / deleted / login / logout ...');
            $table->jsonb('changed_values')->nullable()->comment('JSON of old and new values of the changed fields');
            $table->string('ip_address', 45)->nullable()->comment('IP address the request came from');
            $userAudit($table, createdByRequired: false);
            $table->index(['business_id', 'module_name', 'record_id']);
            $table->index(['client_id', 'created_at']);
            $table->index(['module_name', 'record_id']); // admin Audit log: trail of one record
            $table->index('created_at'); // housekeeping retention
        });

        Schema::create('notifications', function (Blueprint $table) use ($userAudit) {
            $table->comment('Every fired notification on every channel, sent or failed; the client panel shows push only');
            $table->id('notification_id')->comment('Primary key');
            $table->unsignedBigInteger('client_id')->nullable()->comment('clients.client_id it concerns');
            $table->unsignedBigInteger('business_id')->nullable()->comment('businesses.business_id it concerns');
            $table->unsignedBigInteger('user_id')->nullable()->comment('users.user_id it was sent to; NULL for an outside contact or an admin');
            $table->unsignedBigInteger('admin_id')->nullable()->comment('admins.admin_id it was sent to (admin panel bell + push)');
            $table->enum('channel', ['email', 'push', 'whatsapp', 'sms'])->comment('Delivery channel');
            $table->string('event_name', 50)->comment('Why it was sent: low_stock, order_confirmed, subscription_expiring ...');
            $table->string('recipient', 191)->nullable()->comment('Email (lowercase) or phone; NULL for push (sent to the user\'s devices)');
            $table->string('title', 150)->nullable()->comment('Title / subject');
            $table->text('body')->comment('Message text');
            $table->jsonb('payload')->nullable()->comment('Data for the app: deep link, record IDs');
            $table->enum('status', ['queued', 'sent', 'failed'])->default('queued')->comment('queued -> sent / failed');
            $table->string('provider', 30)->nullable()->comment('Who delivered it: fcm, smtp, msg91, twilio, gupshup');
            $table->string('provider_message_id', 100)->nullable()->comment('Message ID returned by the provider');
            $table->jsonb('delivery_details')->nullable()->comment('Per-device push results / provider response summary');
            $table->string('error_message')->nullable()->comment('Last failure reason');
            $table->unsignedTinyInteger('attempt_count')->default(0)->comment('Number of send attempts');
            $table->dateTime('sent_at')->nullable()->comment('When it was delivered to the provider');
            $table->dateTime('read_at')->nullable()->comment('When the user read it (push only; the bell in the client panel)');
            $userAudit($table, createdByRequired: false);
            $table->index(['user_id', 'channel', 'read_at']);
            $table->index(['admin_id', 'read_at']);
            $table->index(['client_id', 'created_at']);
            $table->index(['status', 'created_at']);
            $table->index('created_at'); // housekeeping retention
        });
        DB::statement('ALTER TABLE notifications ADD CONSTRAINT notifications_recipient_lowercase CHECK (MD5(recipient) = MD5(LOWER(recipient)))');
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('z_application_log');
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('commissions');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
        Schema::dropIfExists('purchase_items');
        Schema::dropIfExists('purchases');
        Schema::dropIfExists('parties');
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('product_batches');
        Schema::dropIfExists('stocks');
        Schema::dropIfExists('products');
        Schema::dropIfExists('categories');
        Schema::dropIfExists('business_users');
        Schema::dropIfExists('warehouses');
        Schema::dropIfExists('business_addresses');
        Schema::dropIfExists('business_contracts');
        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('subscription_payments');
        Schema::dropIfExists('businesses');
        Schema::dropIfExists('clients');
        Schema::dropIfExists('users');
        Schema::dropIfExists('plans');
        Schema::dropIfExists('system_configs');
        Schema::dropIfExists('admin_password_reset_tokens');
        Schema::dropIfExists('admin_devices');
        Schema::dropIfExists('cron_logs');
        Schema::dropIfExists('crons');
        Schema::dropIfExists('admins');
    }
};
