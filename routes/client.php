<?php

use Illuminate\Support\Facades\Route;

// Client portal API (Vue): /api/v1/client/*, route names client.v1.*; owner and partner routes of a client.
// A breaking change gets a v2 group below with only the endpoints that changed; v1 keeps working.
Route::prefix('v1/client')->name('v1.')->group(function (): void {
    //
});
