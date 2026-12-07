<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The whole database in one file, read top to bottom: framework tables, then LEVEL 0 → 5. */
return new class extends Migration
{
    public function up(): void
    {
        // Who created / last changed the row; NULL for sign-up, the system, a seeder or the console.
        $audit = static function (Blueprint $table, string $who = 'users.user_id'): void {
            $table->unsignedBigInteger('created_by')->nullable()->comment("{$who} who created the row; NULL when created by the system");
            $table->unsignedBigInteger('updated_by')->nullable()->comment("{$who} who last changed the row");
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
            $table->dateTime('last_used_at')->nullable()->comment('Last request made with it');
            $table->dateTime('expires_at')->nullable()->index()->comment('Token stops working after this');
            $table->dateTime('created_at')->nullable()->comment('When the person signed in');
            $table->dateTime('updated_at')->nullable()->comment('When the row last changed');
            $table->index(['tokenable_type', 'tokenable_id']);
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

        Schema::create('application_logs', function (Blueprint $table) use ($audit) {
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
            $table->index(['module_name', 'action', 'application_log_id']);
            $table->index(['module_name', 'record_id', 'application_log_id']);
            $table->index(['admin_id', 'application_log_id']);
            $table->foreign('admin_id')->references('admin_id')->on('admins')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['application_logs', 'notifications', 'personal_access_tokens', 'users', 'password_reset_tokens', 'admins', 'failed_jobs', 'jobs', 'cache_locks', 'cache'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
