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

    // Sign-in returns to {frontend}/auth/{provider}/callback of the admin or client frontend; register both URLs with the provider.
    'socialite' => [
        'google' => [
            'enabled' => (bool) env('GOOGLE_LOGIN_ENABLED', false),
            'client_id' => env('GOOGLE_CLIENT_ID'),
            'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        ],

        'github' => [
            'enabled' => (bool) env('GITHUB_LOGIN_ENABLED', false),
            'client_id' => env('GITHUB_CLIENT_ID'),
            'client_secret' => env('GITHUB_CLIENT_SECRET'),
        ],
    ],

    // Admin → Audit log (z_application_logs) and every z_<module>_logs table: rows older than this are deleted by the daily schedule.
    'audit_log' => [
        'retention_days' => (int) env('AUDIT_LOG_RETENTION_DAYS', 365),
    ],

    // NotifyHandler: email goes through config/mail.php; SMS / WhatsApp / push provider is picked here (log = Laravel log only).
    'notification' => [
        'sms' => [
            'provider' => env('SMS_PROVIDER', 'log'),
            'twilio' => [
                'sid' => env('TWILIO_SID'),
                'token' => env('TWILIO_TOKEN'),
                'from' => env('TWILIO_FROM'),
            ],
        ],

        // Twilio account (sid / token) is shared with SMS; only the WhatsApp sender number differs.
        'whatsapp' => [
            'provider' => env('WHATSAPP_PROVIDER', 'log'),
            'twilio' => [
                'from' => env('TWILIO_WHATSAPP_FROM'),
            ],
        ],

        'push' => [
            'provider' => env('PUSH_PROVIDER', 'log'),
            // Path of the Firebase service-account JSON file, kept out of git.
            'fcm_credentials' => env('FCM_CREDENTIALS'),
        ],

        // Outside production every email goes only here; empty = not sent, logged as failed.
        'mail_test_to' => env('MAIL_TEST_TO'),

        'retention_days' => (int) env('NOTIFICATION_RETENTION_DAYS', 60),
    ],

    'api_error_alert' => [
        'google_chat' => [
            'webhook_url' => env('API_ERROR_ALERT_WEBHOOK_URL'),
        ],
    ],

];
