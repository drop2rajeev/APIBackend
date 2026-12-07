<?php

use Illuminate\Support\Facades\Route;

// Employee portal API (Vue): /api/v1/employee/*, route names employee.v1.*; the token is bound to one client.
// A breaking change gets a v2 group below with only the endpoints that changed; v1 keeps working.
Route::prefix('v1/employee')->name('v1.')->group(function (): void {
    //
});
