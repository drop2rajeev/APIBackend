<?php

use Illuminate\Support\Facades\Route;

// Client portal API (Vue): /api/v1/client/*, route names client.v1.*; owner and partner routes of a client.
// A breaking change gets a v2 group below with only the endpoints that changed; v1 keeps working.
// Users get tokens only after verifying their email, so a user access token already proves a verified email.
Route::prefix('v1/client')->name('v1.')->middleware(['auth:sanctum', 'abilities:user'])->group(function (): void {
    //
});
