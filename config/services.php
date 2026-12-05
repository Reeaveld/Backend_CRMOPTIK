<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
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

    'whatsapp' => [
        'driver' => env('WHATSAPP_DRIVER', 'meta'), // 'meta' atau 'fonnte'
    ],

    'meta' => [
        'mode'            => env('META_WA_MODE', 'live'),          // 'live' atau 'dry_run'
        'token'           => env('META_WA_TOKEN', ''),
        'phone_number_id' => env('META_PHONE_NUMBER_ID', '1535204779672931'),
        'waba_id'         => env('META_WABA_ID', '1499221748793284'),
        'api_version'     => env('META_WA_API_VERSION', 'v19.0'),
        'app_secret'      => env('META_WA_APP_SECRET', ''),
    ],

    'fonnte' => [
        'mode'           => env('FONNTE_MODE', 'dry_run'),       // 'dry_run' atau 'live'
        'api_token'      => env('FONNTE_API_TOKEN', ''),
        'api_url'        => env('FONNTE_API_URL', 'https://api.fonnte.com/send'),
        'pacing_seconds' => env('FONNTE_PACING_SECONDS', 2),     // Jeda anti-spam detik per pesan
        'webhook_secret' => env('FONNTE_WEBHOOK_SECRET', ''),    // Rahasia bersama untuk webhook status; kosong = webhook nonaktif
    ],

    'bpjs' => [
        'invoice_pattern' => env('BPJS_INVOICE_PATTERN', '0115[O0-9]006L'),
    ],

];
