<?php

use App\Models\Admin;
use App\Models\User;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// The only way to add a super admin (no registration); the password is typed, never passed on the command line.
Artisan::command('admin:create {email} {username} {name}', function (string $email, string $username, string $name): int {
    $data = ['email' => Str::lower(trim($email)), 'username' => Str::lower(trim($username)), 'name' => trim($name), 'password' => $this->secret('Password (min 8 characters)')];
    $validator = Validator::make($data, [
        'email' => ['required', 'email:rfc', 'max:150', 'unique:admins,email'],
        'username' => ['required', ...User::USERNAME_RULES, 'unique:admins,username'],
        'name' => ['required', 'string', 'max:100'],
        'password' => ['required', 'string', 'min:8'],
    ]);

    if ($validator->fails()) {
        $this->error($validator->errors()->first());

        return 1;
    }

    // Created verified: the person running the console vouches for the address.
    $admin = Admin::query()->create([...$validator->validated(), 'email_verified_at' => now()]);
    $this->info("Admin #{$admin->admin_id} ({$admin->email}) created.");

    return 0;
})->purpose('Create a super admin');
