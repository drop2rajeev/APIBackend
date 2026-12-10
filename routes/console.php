<?php

use App\Models\Admin;
use App\Models\ApplicationLog;
use App\Models\ModuleLog;
use App\Services\AuthService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// The only way to add a super admin (no registration); the password is typed, never passed on the command line.
Artisan::command('admin:create {email} {name}', function (string $email, string $name): int {
    $data = ['email' => Str::lower(trim($email)), 'name' => trim($name), 'password' => $this->secret('Password (min 8 characters)')];
    $validator = Validator::make($data, [
        'email' => ['required', 'email:rfc', 'max:150', 'unique:admins,email'],
        'name' => ['required', 'string', 'max:100'],
        'password' => ['required', 'string', 'min:8'],
    ]);

    if ($validator->fails()) {
        $this->error($validator->errors()->first());

        return 1;
    }

    // Unverified until the emailed link is opened (or admin:verify): no admin API answers before that.
    $admin = Admin::query()->create($validator->validated());
    app(AuthService::class)->sendVerifyEmail($admin);
    $this->info("Admin #{$admin->admin_id} ({$admin->email}) created; a verify link was emailed.");

    return 0;
})->purpose('Create a super admin');

// Bypass only: the normal way is the emailed link, exactly as for users.
Artisan::command('admin:verify {email}', function (string $email): int {
    $admin = Admin::query()->where('email', Str::lower(trim($email)))->first();

    if ($admin === null) {
        $this->error('No admin uses this email.');

        return 1;
    }

    $admin->markEmailAsVerified();
    $this->info("Admin #{$admin->admin_id} ({$admin->email}) verified.");

    return 0;
})->purpose('Mark a super admin email as verified');

// Every sign-in leaves two token rows; expired ones are dropped daily so the table stays small.
Schedule::command('sanctum:prune-expired --hours=24')->daily();

// Audit rows past services.audit_log.retention_days, in batches of one DELETE each.
Schedule::call(static fn (): int => ApplicationLog::clearExpired())->name('audit-log:clear-expired')->daily();
Schedule::call(static fn (): int => ModuleLog::clearExpired())->name('module-logs:clear-expired')->daily();
