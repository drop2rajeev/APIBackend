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

    // Secrets only: every on/off switch and public id lives in the APP_SETTINGS / LOGIN system configs (Admin → System Config).

    // Error alerts read APP_SETTINGS.error_alert; these values are the first seed and the fallback when the DB is down (an outage must still alert).
    'error_alert' => [
        'enabled' => (bool) env('ERROR_ALERT_ENABLED', false),
        'environments' => array_values(array_filter(explode(',', (string) env('ERROR_ALERT_ENVIRONMENTS', 'staging,uat,production')))),
        'platforms' => array_values(array_filter(explode(',', (string) env('ERROR_ALERT_PLATFORMS', 'google_chat')))),
        'queue' => 'default',
        'dedupe_minutes' => 10,
        'max_per_minute' => 20,
        'google_chat_webhook' => env('ERROR_ALERT_GOOGLE_CHAT_WEBHOOK'),
    ],

    'google' => ['client_secret' => env('GOOGLE_CLIENT_SECRET')],

    'github' => ['client_secret' => env('GITHUB_CLIENT_SECRET')],

    // Firebase service-account JSON file, kept outside the repo.
    'fcm' => ['credentials_path' => env('FCM_CREDENTIALS_PATH')],

    'twilio' => ['sid' => env('TWILIO_SID'), 'token' => env('TWILIO_TOKEN')],

];
