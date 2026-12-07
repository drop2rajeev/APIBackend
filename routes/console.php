<?php

use App\Handlers\OtpHandler;
use App\Models\Admin;
use App\Services\CronService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// No sign-up for admins: the first (and every) super admin is created from the server shell.
Artisan::command('admin:create {email} {name} {--phone= : Mobile with country code, e.g. +919876543210, for SMS one-time codes}', function (string $email, string $name) {
    $password = $this->secret('Password (12+ characters, upper + lower case, a number and a symbol)');

    $validator = Validator::make(
        ['email' => $email, 'name' => $name, 'password' => $password, 'phone' => $this->option('phone')],
        ['email' => ['required', 'email', 'max:150', 'unique:admins,email'], 'name' => ['required', 'max:100'], 'phone' => ['nullable', 'regex:/^\+[1-9]\d{7,14}$/'], 'password' => ['required', Password::min(12)->mixedCase()->numbers()->symbols()]],
    );

    if ($validator->fails()) {
        $this->error($validator->errors()->first());

        return 1;
    }

    Admin::create(['email' => $email, 'name' => $name, 'password' => $password, 'phone' => $this->option('phone')])->sendEmailVerificationNotification();
    $this->info("Super admin {$email} created. A verification link was emailed; until it is opened the panel shows only the verify-email page.");

    return 0;
})->purpose('Create a super admin login for the /admin panel');

// Manual verification from the server shell, for an admin whose email is trusted without the emailed link.
Artisan::command('admin:verify {email}', function (string $email) {
    $admin = Admin::query()->where('email', mb_strtolower(trim($email)))->first();

    if ($admin === null) {
        $this->error("No admin account is registered with {$email}.");

        return 1;
    }

    $admin->markEmailAsVerified();
    $this->info("Super admin {$admin->email} is verified.");

    return 0;
})->purpose('Mark a super admin email as verified without the emailed link');

// Daily upkeep, registered as a cron by the seeder: fails runs whose worker died, deletes logs past the RETENTION config.
Artisan::command('app:housekeeping', function () {
    foreach (app(CronService::class)->housekeeping() as $step => $rows) {
        $this->line(str_pad($step, 20) . $rows);
    }

    return 0;
})->purpose('Fail stuck cron runs and delete old cron logs, failed jobs, notifications and audit entries (RETENTION config)');

// Daily, registered as a cron by the seeder: deletes one-time codes older than RETENTION.otps_days (10) that are expired or used.
Artisan::command('otp:cleanup', function () {
    $this->info(app(OtpHandler::class)->deleteOldOtps() . ' old one-time code(s) deleted.');

    return 0;
})->purpose('Delete expired / used one-time codes older than 10 days (RETENTION.otps_days)');

// Every active row in `crons` (registered from the admin panel) joins the scheduler; run `php artisan schedule:run` every minute from the server cron.
app(CronService::class)->registerSchedule(Schedule::getFacadeRoot());
