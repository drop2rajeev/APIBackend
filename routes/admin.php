<?php

use Illuminate\Support\Facades\Route;

// Admin panel API (React): /api/v1/admin/*, route names admin.v1.*; every route here accepts only an Admin token.
// A breaking change gets a v2 group below with only the endpoints that changed; v1 keeps working.
Route::prefix('v1/admin')->name('v1.')->group(function (): void {
    //
});
