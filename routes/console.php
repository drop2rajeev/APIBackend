<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// No sign-up for admins: the first (and every) super admin is created from the server shell.
Artisan::command('admin:create {email} {name}', function (string $email, string $name) {
    $password = $this->secret('Password (12+ characters, upper + lower case, a number and a symbol)');

    $validator = Illuminate\Support\Facades\Validator::make(
        ['email' => $email, 'name' => $name, 'password' => $password],
        ['email' => ['required', 'email', 'max:150', 'unique:admins,email'], 'name' => ['required', 'max:100'], 'password' => ['required', Illuminate\Validation\Rules\Password::min(12)->mixedCase()->numbers()->symbols()]],
    );

    if ($validator->fails()) {
        $this->error($validator->errors()->first());

        return 1;
    }

    App\Models\Admin::create(['email' => $email, 'name' => $name, 'password' => $password])->sendEmailVerificationNotification();
    $this->info("Super admin {$email} created. A verification link was emailed; until it is opened the panel shows only the verify-email page.");

    return 0;
})->purpose('Create a super admin login for the /admin panel');

// Manual verification from the server shell, for an admin whose email is trusted without the emailed link.
Artisan::command('admin:verify {email}', function (string $email) {
    $admin = App\Models\Admin::query()->where('email', mb_strtolower(trim($email)))->first();

    if ($admin === null) {
        $this->error("No admin account is registered with {$email}.");

        return 1;
    }

    $admin->markEmailAsVerified();
    $this->info("Super admin {$admin->email} is verified.");

    return 0;
})->purpose('Mark a super admin email as verified without the emailed link');

// Every active row in `crons` (registered from the admin panel) joins the scheduler; run `php artisan schedule:run` every minute from the server cron.
app(App\Services\CronService::class)->registerSchedule(Schedule::getFacadeRoot());
