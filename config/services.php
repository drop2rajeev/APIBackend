<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Social login; build with Socialite::buildProvider(GithubProvider::class, config('services.socialite.github')), not driver().
    'socialite' => [
        'github' => [
            'enabled' => (bool) env('GITHUB_LOGIN_ENABLED', false),
            'client_id' => env('GITHUB_CLIENT_ID'),
            'client_secret' => env('GITHUB_CLIENT_SECRET'),
            'redirect' => env('GITHUB_REDIRECT_URI'),
        ],

        'google' => [
            'enabled' => (bool) env('GOOGLE_LOGIN_ENABLED', false),
            'client_id' => env('GOOGLE_CLIENT_ID'),
            'client_secret' => env('GOOGLE_CLIENT_SECRET'),
            'redirect' => env('GOOGLE_REDIRECT_URI'),
        ],
    ],

    // Firebase Cloud Messaging (push). Server sends with the service-account JSON (secret file); the web keys are public and used by the browser.
    'fcm' => [
        'enabled' => (bool) env('FCM_ENABLED', false),
        'credentials_path' => env('FCM_CREDENTIALS_PATH'),
        'web' => [
            'apiKey' => env('FCM_WEB_API_KEY'),
            'projectId' => env('FCM_PROJECT_ID'),
            'messagingSenderId' => env('FCM_SENDER_ID'),
            'appId' => env('FCM_APP_ID'),
            'vapidKey' => env('FCM_VAPID_KEY'),
        ],
    ],

    // System-error alerts to chat platforms; a new platform = a send method in ExceptionHandler + an entry under 'platforms'.
    'error_alert' => [
        'enabled' => (bool) env('ERROR_ALERT_ENABLED', false),
        'environments' => array_filter(explode(',', (string) env('ERROR_ALERT_ENVIRONMENTS', 'staging,production'))),
        'enabled_platforms' => array_filter(explode(',', (string) env('ERROR_ALERT_PLATFORMS', 'google_chat'))),
        'queue' => env('ERROR_ALERT_QUEUE', 'default'),
        'dedupe_minutes' => (int) env('ERROR_ALERT_DEDUPE_MINUTES', 10),
        'max_per_minute' => (int) env('ERROR_ALERT_MAX_PER_MINUTE', 20),
        'platforms' => [
            'google_chat' => [
                'webhook_url' => env('ERROR_ALERT_GOOGLE_CHAT_WEBHOOK'),
            ],
        ],
    ],

];
