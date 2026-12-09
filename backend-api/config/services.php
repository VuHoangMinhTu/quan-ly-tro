<?php

return [

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),
    ],

    'payos' => [
        'new_requests_enabled' => false,
        'merchant_api_enabled' => false,
        // Legacy credentials are available only to this one landlord during migration.
        'global_fallback_landlord_id' => env('PAYOS_GLOBAL_FALLBACK_LANDLORD_ID'),
        'client_id' => env('PAYOS_CLIENT_ID'),
        'api_key' => env('PAYOS_API_KEY'),
        'checksum_key' => env('PAYOS_CHECKSUM_KEY'),
        'return_url' => env('PAYOS_RETURN_URL'),
        'cancel_url' => env('PAYOS_CANCEL_URL'),
        'webhook_url' => env('PAYOS_WEBHOOK_URL'),
        // 9 for non-linked bank accounts; 0 disables BeeHouse's length limit
        // for a linked channel. Invalid/empty values must not enable this mode.
        'description_max_length' => filter_var(env('PAYOS_DESCRIPTION_MAX_LENGTH', 9), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 0, 'default' => 9],
        ]),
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

];
