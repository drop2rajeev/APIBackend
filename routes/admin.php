<?php

use App\Http\Controllers\Admin\AdminAuthController;
use App\Http\Controllers\Admin\CronController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\NotificationController;
use Illuminate\Support\Facades\Route;

// Super admin web panel (Blade + Bootstrap, session guard "admin"): /admin/*, names admin.*, middleware group "web". No registration.
// Each throttle has its own prefix, so failed logins never use up the forgot / reset attempts (5 per minute each, per IP).

Route::middleware('guest:admin')->controller(AdminAuthController::class)->group(function (): void {
    Route::get('login', 'showLogin')->name('login');
    Route::post('login', 'login')->middleware('throttle:5,1,admin-login')->name('login.submit');
    Route::get('forgot-password', 'showForgotPassword')->name('password.request');
    Route::post('forgot-password', 'sendResetLink')->middleware('throttle:5,1,admin-forgot')->name('password.email');
    Route::get('reset-password/{token}', 'showResetPassword')->name('password.reset');
    Route::post('reset-password', 'resetPassword')->middleware('throttle:5,1,admin-reset')->name('password.update');
    Route::get('auth/{provider}/redirect', 'socialRedirect')->middleware('throttle:10,1,admin-social')->name('social.redirect');
    Route::get('auth/{provider}/callback', 'socialCallback')->middleware('throttle:10,1,admin-social')->name('social.callback');
});

// Logged in, email not necessarily verified yet.
Route::middleware('auth:admin')->controller(AdminAuthController::class)->group(function (): void {
    Route::get('verify-email', 'showVerifyNotice')->name('verification.notice');
    Route::get('verify-email/{id}/{hash}', 'verifyEmail')->middleware(['signed', 'throttle:6,1,admin-verify'])->name('verification.verify');
    Route::post('verify-email/resend', 'resendVerification')->middleware('throttle:3,1,admin-verify-resend')->name('verification.send');
    Route::post('logout', 'logout')->name('logout');
});

// Logged in with a verified email: every panel page lives here.
Route::middleware(['auth:admin', 'verified:admin.verification.notice'])->group(function (): void {
    Route::get('/', DashboardController::class)->name('dashboard');
    Route::post('devices', [NotificationController::class, 'registerDevice'])->middleware('throttle:10,1,admin-devices')->name('devices.store');
    Route::post('notifications/read', [NotificationController::class, 'markAllRead'])->name('notifications.read');

    Route::controller(CronController::class)->prefix('crons')->name('crons.')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::put('{cron}', 'update')->name('update');
        Route::post('{cron}/toggle', 'toggle')->name('toggle');
        Route::delete('{cron}', 'destroy')->name('destroy');
        Route::post('{cron}/run', 'runCron')->middleware('throttle:10,1,admin-cron-run')->name('run');
        Route::post('run-command', 'runCommand')->middleware('throttle:10,1,admin-cron-run')->name('run-command');
        Route::get('logs/{cronLog}', 'showLog')->name('logs.show');
    });
});
