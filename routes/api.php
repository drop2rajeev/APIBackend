<?php

use Illuminate\Support\Facades\Route;

// Every API route, under /api. Common routes (not tied to one portal) go in the v1 group here: sign-in /v1/auth/*, lookups …
// A breaking change gets a v2 group below with only the endpoints that changed; v1 keeps working.
Route::prefix('v1')->name('v1.')->group(function (): void {
    //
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
