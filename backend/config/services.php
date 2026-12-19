<?php

return [
    // Every Vynerix ERP signs in with Google through one shared OAuth client (option A in
    // docs/deployment.md). A client ID is public, so it ships as the default: a new deployment has
    // Google sign-in without setup once its address is added to the client's Authorized JavaScript
    // origins. Set APP_GOOGLE_CLIENT_ID to a company's own client ID to override, or to "off" to hide
    // the button. Only the ID is used (ID-token sign-in): never put a client secret here.
    'google' => [
        'client_id' => (function (): string {
            $raw = env('APP_GOOGLE_CLIENT_ID', '');
            if ($raw === false) {
                return ''; // env() turns the text "false" into a boolean
            }
            $value = trim((string) $raw);

            return match (strtolower($value)) {
                '' => '738273407491-8lep5sg3cm09hvs3jmcv0f3e8boki2bf.apps.googleusercontent.com',
                'off', 'false', 'none', 'disabled' => '',
                default => $value,
            };
        })(),
    ],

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

    // Live-dashboard push updates (DashboardBroadcastService). Not wired through
    // Laravel's Broadcasting/Echo facades -- this app has no persistent queue
    // worker on shared hosting, and ShouldBroadcast events queue by default, so
    // calling the Pusher SDK directly keeps a trigger a plain synchronous call.
    'pusher' => [
        'app_id' => env('PUSHER_APP_ID'),
        'key' => env('PUSHER_APP_KEY'),
        'secret' => env('PUSHER_APP_SECRET'),
        'cluster' => env('PUSHER_APP_CLUSTER'),
        // Set only for a self-hosted Pusher-compatible server such as Laravel Reverb (needs a VPS).
        'host' => env('PUSHER_HOST'),
        'port' => env('PUSHER_PORT'),
        'scheme' => env('PUSHER_SCHEME'),
    ],

    // Pixel-Perfect AI Vision OCR for Purchase Invoice Inwarding
    // Ultra-lightweight HTTPS API calls: zero server RAM, zero Python/C++, 100% Hostinger shared hosting safe.
    'gemini' => [
        'key' => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-3.6-flash'),
    ],

    'openai' => [
        'key' => env('OPENAI_API_KEY'),
        'model' => env('OPENAI_MODEL', 'gpt-4o-mini'),
    ],

    // ops:error-alerts: new errors go to every admin's notification bell, and to this address when set.
    'ops_alerts' => [
        'email' => env('OPS_ALERT_EMAIL'),
        'cooldown_minutes' => (int) env('OPS_ALERT_COOLDOWN_MINUTES', 60),
    ],

    'space_ocr' => [
        'key' => env('SPACE_OCR_API_KEY'),
        'endpoint' => env('SPACE_OCR_ENDPOINT', 'https://api.space-ocr.com/ocr/markdown'),
    ],

];
