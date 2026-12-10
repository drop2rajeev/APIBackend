<?php

// Inbound third-party webhooks: /webhooks/* on the stateless "api" middleware group (no session, cookies or CSRF); each one verifies the sender's signature.

use App\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

// Razorpay payment-link events for one client integration; the integration's own webhook secret verifies the body.
Route::post('razorpay/{integration}', [WebhookController::class, 'razorpay'])->whereNumber('integration')->middleware('throttle:webhooks')->name('razorpay');
