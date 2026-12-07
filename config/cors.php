<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your settings for cross-origin resource sharing
    | or "CORS". This determines what cross-origin operations may execute
    | in web browsers. You are free to adjust these settings as needed.
    |
    | To learn more: https://developer.mozilla.org/en-US/docs/Web/HTTP/CORS
    |
    */

    'paths' => ['api/*'],

    'allowed_methods' => ['*'],

    // Only our own frontends (comma-separated FRONTEND_URLS).
    'allowed_origins' => array_filter(array_map('trim', explode(',', (string) env('FRONTEND_URLS', '')))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    // Lets the frontends read when a 429 may retry.
    'exposed_headers' => ['Retry-After'],

    // Browsers cache the preflight for a day: one OPTIONS call instead of one per request.
    'max_age' => 86400,

    'supports_credentials' => false,

];
