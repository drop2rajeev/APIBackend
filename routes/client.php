<?php

namespace App\Http\Controllers\API;

use Illuminate\Support\Facades\Route;

// Client portal API (Vue): /api/v1/client/*, route names client.v1.*; owner routes of a client (partners / staff come later).
// A breaking change gets a v2 group below with only the endpoints that changed; v1 keeps working.
// Users get tokens only after verifying their email, so a user access token already proves a verified email.
Route::prefix('v1/client')->name('v1.')->middleware(['auth:sanctum', 'abilities:user'])->group(function (): void {
    Route::get('onboarding', [V1\Client\BusinessController::class, 'onboardingStatus'])->name('onboarding');
    Route::get('plans', [V1\Client\PlanController::class, 'index'])->name('plans');

    // Businesses: every {business} is looked up among the signed-in owner's own (another owner's id = 404).
    Route::get('businesses/options', [V1\Client\BusinessController::class, 'formOptions'])->name('businesses.options');
    Route::get('businesses', [V1\Client\BusinessController::class, 'index'])->name('businesses.index');
    Route::post('businesses', [V1\Client\BusinessController::class, 'store'])->name('businesses.store');
    Route::get('businesses/{business}', [V1\Client\BusinessController::class, 'show'])->whereNumber('business')->name('businesses.show');
    Route::put('businesses/{business}', [V1\Client\BusinessController::class, 'update'])->whereNumber('business')->name('businesses.update');
    Route::put('businesses/{business}/address', [V1\Client\BusinessController::class, 'updateAddress'])->whereNumber('business')->name('businesses.address');
    Route::post('businesses/{business}/logo', [V1\Client\BusinessController::class, 'uploadLogo'])->whereNumber('business')->name('businesses.logo');
    Route::post('businesses/{business}/trial', [V1\Client\BusinessController::class, 'startTrial'])->whereNumber('business')->name('businesses.trial');

    Route::get('settings', [V1\Client\SettingController::class, 'show'])->name('settings.show');
    Route::put('settings/profile', [V1\Client\SettingController::class, 'updateProfile'])->name('settings.profile');
    Route::put('settings/company', [V1\Client\SettingController::class, 'updateCompany'])->name('settings.company');
});
