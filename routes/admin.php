<?php

namespace App\Http\Controllers\API;

use Illuminate\Support\Facades\Route;

// Admin panel API (React): /api/v1/admin/*, route names admin.v1.*; every route here accepts only an Admin token.
// A breaking change gets a v2 group below with only the endpoints that changed; v1 keeps working.
Route::prefix('v1/admin')->name('v1.')->group(function (): void {
    // Admin sign-in: same controller as users, no registration.
    Route::prefix('auth')->name('auth.')->group(function (): void {
        Route::post('login', [V1\AuthController::class, 'login'])->middleware('throttle:5,1,admin-login')->name('login');
        Route::post('forgot-password', [V1\AuthController::class, 'forgotPassword'])->middleware('throttle:5,1,admin-forgot-password')->name('forgot-password');
        Route::post('reset-password', [V1\AuthController::class, 'resetPassword'])->middleware('throttle:5,1,admin-reset-password')->name('reset-password');
        Route::get('social/{provider}/redirect', [V1\AuthController::class, 'socialRedirect'])->middleware('throttle:10,1,admin-social-redirect')->name('social.redirect');
        Route::post('social/{provider}/callback', [V1\AuthController::class, 'socialCallback'])->middleware('throttle:10,1,admin-social-callback')->name('social.callback');
        Route::get('verify-email/{id}/{hash}', [V1\AuthController::class, 'verifyEmail'])->middleware(['signed', 'throttle:6,1,admin-verify-email'])->whereNumber('id')->name('verify-email');

        Route::post('refresh', [V1\AuthController::class, 'refresh'])->middleware(['auth:sanctum', 'abilities:admin-refresh', 'throttle:10,1,admin-refresh'])->name('refresh');

        Route::middleware(['auth:sanctum', 'abilities:admin'])->group(function (): void {
            Route::get('my-profile', [V1\AuthController::class, 'myProfile'])->name('my-profile');
            Route::post('logout', [V1\AuthController::class, 'logout'])->name('logout');
            Route::post('logout-all', [V1\AuthController::class, 'logoutAll'])->name('logout-all');
        });
    });
});
