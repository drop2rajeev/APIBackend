<?php

namespace App\Http\Controllers\API;

use Illuminate\Support\Facades\Route;

// Every API route, under /api. Common routes (not tied to one portal) go in the v1 group here: sign-in /v1/auth/*, lookups …
// A breaking change gets a v2 group below with only the endpoints that changed; v1 keeps working.
Route::prefix('v1')->name('v1.')->group(function (): void {
    // Sign-in of client / employee portal users.
    Route::prefix('auth')->name('auth.')->group(function (): void {
        Route::post('login', [V1\AuthController::class, 'login'])->middleware('throttle:auth-login')->name('login');
        Route::post('register', [V1\AuthController::class, 'register'])->middleware('throttle:auth-email')->name('register');
        Route::post('forgot-password', [V1\AuthController::class, 'forgotPassword'])->middleware('throttle:auth-email')->name('forgot-password');
        Route::post('reset-password', [V1\AuthController::class, 'resetPassword'])->middleware('throttle:auth-email')->name('reset-password');
        Route::get('social/providers', [V1\AuthController::class, 'socialProviders'])->middleware('throttle:auth-page')->name('social.providers');
        Route::get('social/{provider}/redirect', [V1\AuthController::class, 'socialRedirect'])->middleware('throttle:auth-social')->name('social.redirect');
        Route::post('social/{provider}/callback', [V1\AuthController::class, 'socialCallback'])->middleware('throttle:auth-social')->name('social.callback');
        Route::get('verify-email/{id}/{hash}', [V1\AuthController::class, 'verifyEmail'])->middleware(['signed', 'throttle:auth-verify'])->whereNumber('id')->name('verify-email');

        Route::post('refresh', [V1\AuthController::class, 'refresh'])->middleware(['auth:sanctum', 'abilities:user-refresh', 'throttle:auth-refresh'])->name('refresh');

        Route::middleware(['auth:sanctum', 'abilities:user'])->group(function (): void {
            Route::get('my-profile', [V1\AuthController::class, 'myProfile'])->name('my-profile');
            Route::get('workplaces', [V1\AuthController::class, 'workplaces'])->name('workplaces');
            Route::post('workplace', [V1\AuthController::class, 'switchWorkplace'])->middleware('throttle:auth-workplace')->name('workplace');
            Route::post('logout', [V1\AuthController::class, 'logout'])->name('logout');
            Route::post('logout-all', [V1\AuthController::class, 'logoutAll'])->name('logout-all');
        });
    });
});

// One file per portal; each sets its own version + portal prefix (v1/admin …).
Route::name('admin.')->group(function (): void {
    require __DIR__.'/admin.php';
});

Route::name('client.')->group(function (): void {
    require __DIR__.'/client.php';
});

Route::name('employee.')->group(function (): void {
    require __DIR__.'/employee.php';
});

// Testing-only tools; dev.php itself registers them only on a local / staging setup.
Route::name('dev.')->group(function (): void {
    require __DIR__.'/dev.php';
});
