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

    'meilisearch' => [
        'host' => env('MEILISEARCH_HOST', 'http://127.0.0.1:7700'),
        'key' => env('MEILISEARCH_KEY'),
        // Index names start with this, so tests never touch development data.
        'prefix' => env('MEILISEARCH_PREFIX', 'market_'),
        // Re-index changed products after each request (off in most tests).
        'sync' => (bool) env('MEILISEARCH_SYNC', true),
    ],

    // Text messages (verification codes). No provider is assumed for Syria:
    // `log` writes messages to the log (development), `array` keeps them in
    // memory (tests). A real provider is a new SmsSender implementation.
    'sms' => [
        'driver' => env('SMS_DRIVER', 'log'),
    ],

    // Teryaq Bank (separate service): the market is a merchant there.
    // The key and webhook secret come from the bank's merchant settings.
    'teryaq_bank' => [
        'url' => env('TERYAQ_BANK_URL', 'http://host.docker.internal:8200'),
        'api_key' => env('TERYAQ_BANK_API_KEY'),
        'webhook_secret' => env('TERYAQ_BANK_WEBHOOK_SECRET'),
        'timeout' => (int) env('TERYAQ_BANK_TIMEOUT', 8),
        'payment_ttl_minutes' => (int) env('TERYAQ_BANK_PAYMENT_TTL', 30),
    ],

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

];
