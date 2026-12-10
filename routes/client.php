<?php

namespace App\Http\Controllers\API;

use Illuminate\Support\Facades\Route;

// Client portal API (Vue): /api/v1/client/*, route names client.v1.*; owners, partners and employees of one client.
// A breaking change gets a v2 group below with only the endpoints that changed; v1 keeps working.
// Users get tokens only after verifying their email, so a user access token already proves a verified email.
// Every sign-in is tied to one client (bound_client_id): workplace:setup = none yet or one's own, workplace = anyone working there, workplace:owner = the owner, workplace:partner = the owner or a partner,
// workplace:<area>,<level> = that access in the URL's business (Department::AREAS × LEVELS).
Route::prefix('v1/client')->name('v1.')->middleware(['auth:sanctum', 'abilities:user'])->group(function (): void {
    // Onboarding: works before any workplace is chosen; the first business ties the sign-in to the new account.
    Route::middleware('workplace:setup')->group(function (): void {
        Route::get('onboarding', [V1\Client\BusinessController::class, 'onboardingStatus'])->name('onboarding');
        Route::get('plans', [V1\Client\PlanController::class, 'index'])->name('plans');
        Route::get('businesses', [V1\Client\BusinessController::class, 'index'])->name('businesses.index');
        Route::post('businesses', [V1\Client\BusinessController::class, 'store'])->name('businesses.store');
    });

    // Fixed choices of the business form (types, states, countries), from code and the cache: onboarding and the business profile page.
    Route::get('businesses/options', [V1\Client\BusinessController::class, 'formOptions'])->name('businesses.options');

    // Invites to the signed-in email: before or after choosing a workplace.
    Route::get('invites', [V1\Client\EmployeeController::class, 'invites'])->name('invites.index');
    Route::post('invites/{employee}/accept', [V1\Client\EmployeeController::class, 'accept'])->whereNumber('employee')->name('invites.accept');

    // Anyone working in the client: what they may open there, and their own profile.
    Route::middleware('workplace')->group(function (): void {
        Route::get('my-access', [V1\Client\EmployeeController::class, 'myAccess'])->name('my-access');
        Route::get('settings', [V1\Client\SettingController::class, 'show'])->name('settings.show');
        Route::put('settings/profile', [V1\Client\SettingController::class, 'updateProfile'])->name('settings.profile');
    });

    // Business profile: the "settings" area of that business (view to read, edit to change).
    Route::get('businesses/{business}', [V1\Client\BusinessController::class, 'show'])->whereNumber('business')->middleware('workplace:settings,view')->name('businesses.show');
    Route::put('businesses/{business}', [V1\Client\BusinessController::class, 'update'])->whereNumber('business')->middleware('workplace:settings,edit')->name('businesses.update');
    Route::put('businesses/{business}/address', [V1\Client\BusinessController::class, 'updateAddress'])->whereNumber('business')->middleware('workplace:settings,edit')->name('businesses.address');
    Route::post('businesses/{business}/logo', [V1\Client\BusinessController::class, 'uploadLogo'])->whereNumber('business')->middleware('workplace:settings,edit')->name('businesses.logo');

    // Staff: the "staff" area; departments are client-wide, so only the owner changes them; partners and removing people stay with the owner.
    Route::get('departments', [V1\Client\DepartmentController::class, 'index'])->middleware('workplace:staff,view')->name('departments.index');
    Route::get('businesses/{business}/employees', [V1\Client\EmployeeController::class, 'index'])->whereNumber('business')->middleware('workplace:staff,view')->name('employees.index');
    Route::post('businesses/{business}/employees', [V1\Client\EmployeeController::class, 'store'])->whereNumber('business')->middleware('workplace:staff,edit')->name('employees.store');
    Route::put('businesses/{business}/employees/{employee}', [V1\Client\EmployeeController::class, 'update'])->whereNumber(['business', 'employee'])->middleware('workplace:staff,edit')->name('employees.update');
    Route::patch('businesses/{business}/employees/{employee}/status', [V1\Client\EmployeeController::class, 'setStatus'])->whereNumber(['business', 'employee'])->middleware('workplace:staff,edit')->name('employees.status');
    Route::post('businesses/{business}/employees/{employee}/resend', [V1\Client\EmployeeController::class, 'resend'])->whereNumber(['business', 'employee'])->middleware('workplace:staff,edit')->name('employees.resend');
    Route::post('businesses/{business}/employees/{employee}/restore', [V1\Client\EmployeeController::class, 'restore'])->whereNumber(['business', 'employee'])->middleware('workplace:staff,edit')->name('employees.restore');

    // History tab of each module: the owner, or a partner of that business (any business for the account-wide ones).
    Route::get('businesses/{business}/history', [V1\Client\HistoryController::class, 'business'])->whereNumber('business')->middleware('workplace:partner')->name('businesses.history');
    Route::get('businesses/{business}/employees/history', [V1\Client\HistoryController::class, 'staff'])->whereNumber('business')->middleware('workplace:partner')->name('employees.history');
    Route::get('departments/history', [V1\Client\HistoryController::class, 'departments'])->middleware('workplace:partner')->name('departments.history');
    Route::get('settings/company/history', [V1\Client\HistoryController::class, 'company'])->middleware('workplace:partner')->name('settings.company-history');

    // Owner only: billing, client-wide settings, departments, removing people.
    Route::middleware('workplace:owner')->group(function (): void {
        Route::post('businesses/{business}/trial', [V1\Client\BusinessController::class, 'startTrial'])->whereNumber('business')->name('businesses.trial');

        Route::post('departments', [V1\Client\DepartmentController::class, 'store'])->name('departments.store');
        Route::put('departments/{department}', [V1\Client\DepartmentController::class, 'update'])->whereNumber('department')->name('departments.update');
        Route::delete('departments/{department}', [V1\Client\DepartmentController::class, 'destroy'])->whereNumber('department')->name('departments.destroy');
        Route::post('departments/{department}/restore', [V1\Client\DepartmentController::class, 'restore'])->whereNumber('department')->name('departments.restore');

        Route::delete('businesses/{business}/employees/{employee}', [V1\Client\EmployeeController::class, 'destroy'])->whereNumber(['business', 'employee'])->name('employees.destroy');

        Route::put('settings/company', [V1\Client\SettingController::class, 'updateCompany'])->name('settings.company');
    });
});
