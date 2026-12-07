<?php

use App\Http\Controllers\Admin\AdminAuthController;
use App\Http\Controllers\Admin\AppClientController;
use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\CronController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\JobController;
use App\Http\Controllers\Admin\MaintenanceController;
use App\Http\Controllers\Admin\NotificationController;
use App\Http\Controllers\Admin\SystemConfigController;
use App\Http\Middleware\ConfirmAdminPassword;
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
    Route::get('login/otp', 'showOtpRequest')->name('login.otp');
    Route::post('login/otp', 'sendOtp')->middleware('throttle:5,1,admin-otp-send')->name('login.otp.send');
    Route::get('login/otp/verify', 'showOtpVerify')->name('login.otp.verify');
    Route::post('login/otp/verify', 'verifyOtp')->middleware('throttle:10,1,admin-otp-verify')->name('login.otp.verify.submit');
    Route::post('login/otp/resend', 'resendOtp')->middleware('throttle:5,1,admin-otp-send')->name('login.otp.resend');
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

// Logged in with a verified email: every panel page lives here. auth.session logs out every other session after a password change.
Route::middleware(['auth:admin', 'auth.session', 'verified:admin.verification.notice'])->group(function (): void {
    Route::get('/', DashboardController::class)->name('dashboard');
    Route::get('confirm-password', [AdminAuthController::class, 'showConfirmPassword'])->name('password.confirm');
    Route::post('confirm-password', [AdminAuthController::class, 'confirmPassword'])->middleware('throttle:5,1,admin-confirm')->name('password.confirm.store');
    Route::post('devices', [NotificationController::class, 'registerDevice'])->middleware('throttle:10,1,admin-devices')->name('devices.store');
    Route::post('notifications/read', [NotificationController::class, 'markAllRead'])->name('notifications.read');

    Route::controller(SystemConfigController::class)->prefix('system-config')->name('system-config.')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware(ConfirmAdminPassword::class)->name('store');
        Route::get('{systemConfig}', 'edit')->name('edit');
        Route::put('{systemConfig}', 'update')->middleware(ConfirmAdminPassword::class)->name('update');
        Route::post('{systemConfig}/refresh', 'refresh')->name('refresh');
        Route::delete('{systemConfig}', 'destroy')->middleware(ConfirmAdminPassword::class)->name('destroy');
    });

    Route::get('audit-log', AuditLogController::class)->name('audit-log');

    Route::controller(AppClientController::class)->prefix('apps')->name('apps.')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware(ConfirmAdminPassword::class)->name('store');
        Route::get('{app}', 'show')->whereUuid('app')->name('show');
        Route::put('{app}', 'update')->whereUuid('app')->name('update');
        Route::post('{app}/rotate', 'rotate')->whereUuid('app')->middleware(ConfirmAdminPassword::class)->name('rotate');
        Route::post('{app}/revoke', 'revoke')->whereUuid('app')->middleware(ConfirmAdminPassword::class)->name('revoke');
        Route::post('{app}/restore', 'restore')->whereUuid('app')->middleware(ConfirmAdminPassword::class)->name('restore');
    });

    Route::controller(MaintenanceController::class)->prefix('maintenance')->name('maintenance.')->group(function (): void {
        Route::get('/', 'edit')->name('index');
        Route::put('/', 'update')->middleware(ConfirmAdminPassword::class)->name('update');
    });

    Route::controller(JobController::class)->prefix('jobs')->name('jobs.')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::delete('{queueJob}', 'destroyWaiting')->whereNumber('queueJob')->name('destroy');
        Route::get('failed', 'failed')->name('failed');
        Route::post('failed/retry-all', 'retryAll')->name('failed.retry-all');
        Route::post('failed/flush', 'flushAll')->middleware(ConfirmAdminPassword::class)->name('failed.flush');
        Route::get('failed/{uuid}', 'showFailed')->name('failed.show');
        Route::post('failed/{uuid}/retry', 'retry')->name('failed.retry');
        Route::post('failed/{uuid}/retry-edited', 'retryEdited')->middleware(ConfirmAdminPassword::class)->name('failed.retry-edited');
        Route::delete('failed/{uuid}', 'destroyFailed')->name('failed.destroy');
    });

    Route::controller(CronController::class)->prefix('crons')->name('crons.')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware(ConfirmAdminPassword::class)->name('store');
        Route::get('logs', 'logs')->name('logs');
        Route::patch('bulk-status', 'bulkStatus')->name('bulk-status');
        Route::get('logs/{cronLog}', 'showLog')->name('logs.show');
        Route::post('logs/{cronLog}/stop', 'stop')->name('logs.stop');
        Route::post('logs/{cronLog}/rerun', 'rerun')->middleware(['throttle:10,1,admin-cron-run', ConfirmAdminPassword::class])->name('logs.rerun');
        Route::get('{cron}', 'show')->name('show');
        Route::put('{cron}', 'update')->middleware(ConfirmAdminPassword::class)->name('update');
        Route::post('{cron}/toggle', 'toggle')->name('toggle');
        Route::delete('{cron}', 'destroy')->name('destroy');
        Route::post('{cron}/run', 'runCron')->middleware(['throttle:10,1,admin-cron-run', ConfirmAdminPassword::class])->name('run');
        Route::post('run-command', 'runCommand')->middleware(['throttle:10,1,admin-cron-run', ConfirmAdminPassword::class])->name('run-command');
    });
});
