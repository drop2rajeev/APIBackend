<?php

use Illuminate\Support\Facades\Route;

// Shared by the client and employee portals: one login per person (register, login, email verification, social login).
// Prefix /api/v1/auth, middleware group "api".
Route::prefix('v1/auth')->name('auth.')->group(function (): void {
    //
});
