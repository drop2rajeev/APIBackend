<?php

namespace App\Http\Controllers\API;

use Illuminate\Support\Facades\Route;

// Testing-only tools: /api/v1/dev/*, route names dev.v1.*; registered only on a local / staging setup, so production answers 404.
if (app()->environment(['local', 'staging'])) {
    Route::prefix('v1/dev')->name('v1.')->group(function (): void {
        // Empties every sign-in lock, email wait and per-IP count; the frontends' hidden /dev/clear-limits page calls it.
        Route::post('clear-limits', [V1\AuthController::class, 'clearLimits'])->name('clear-limits');
    });
}
