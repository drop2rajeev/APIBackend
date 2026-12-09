<?php

namespace App\Http\Controllers\API;

use Illuminate\Support\Facades\Route;

// Admin panel API (React): /api/v1/admin/*, route names admin.v1.*; every route here accepts only an Admin token.
// A breaking change gets a v2 group below with only the endpoints that changed; v1 keeps working.
Route::prefix('v1/admin')->name('v1.')->group(function (): void {
    // Admin sign-in: same controller as users, no registration.
    Route::prefix('auth')->name('auth.')->group(function (): void {
        Route::post('login', [V1\AuthController::class, 'login'])->middleware('throttle:auth-login')->name('login');
        Route::post('forgot-password', [V1\AuthController::class, 'forgotPassword'])->middleware('throttle:auth-email')->name('forgot-password');
        Route::post('reset-password', [V1\AuthController::class, 'resetPassword'])->middleware('throttle:auth-email')->name('reset-password');
        Route::get('social/providers', [V1\AuthController::class, 'socialProviders'])->middleware('throttle:auth-page')->name('social.providers');
        Route::get('social/{provider}/redirect', [V1\AuthController::class, 'socialRedirect'])->middleware('throttle:auth-social')->name('social.redirect');
        Route::post('social/{provider}/callback', [V1\AuthController::class, 'socialCallback'])->middleware('throttle:auth-social')->name('social.callback');
        Route::get('verify-email/{id}/{hash}', [V1\AuthController::class, 'verifyEmail'])->middleware(['signed', 'throttle:auth-verify'])->whereNumber('id')->name('verify-email');

        Route::post('refresh', [V1\AuthController::class, 'refresh'])->middleware(['auth:sanctum', 'abilities:admin-refresh', 'throttle:auth-refresh'])->name('refresh');

        Route::middleware(['auth:sanctum', 'abilities:admin'])->group(function (): void {
            Route::get('my-profile', [V1\AuthController::class, 'myProfile'])->name('my-profile');
            Route::post('logout', [V1\AuthController::class, 'logout'])->name('logout');
            Route::post('logout-all', [V1\AuthController::class, 'logoutAll'])->name('logout-all');
        });
    });

    Route::middleware(['auth:sanctum', 'abilities:admin'])->group(function (): void {
        // Security → Audit log: read-only; rows are written by ApplicationLog::record() / recordSignIn().
        Route::get('audit-logs', [V1\Admin\AuditLogController::class, 'index'])->name('audit-logs.index');
        Route::get('audit-logs/filters', [V1\Admin\AuditLogController::class, 'filters'])->name('audit-logs.filters');
        // Plans & prices: paid plans + the one free trial; every write is audited.
        Route::get('plans', [V1\Admin\PlanController::class, 'index'])->name('plans.index');
        Route::post('plans', [V1\Admin\PlanController::class, 'store'])->name('plans.store');
        Route::put('plans/{plan}', [V1\Admin\PlanController::class, 'update'])->whereNumber('plan')->name('plans.update');
        Route::patch('plans/{plan}/status', [V1\Admin\PlanController::class, 'changeSaleStatus'])->whereNumber('plan')->name('plans.status');
        Route::delete('plans/{plan}', [V1\Admin\PlanController::class, 'destroy'])->whereNumber('plan')->name('plans.destroy');

        Route::get('audit-logs/ip/{ip}', [V1\Admin\AuditLogController::class, 'ipDetails'])->where('ip', '[0-9A-Fa-f:.]+')->name('audit-logs.ip');
    });
});
