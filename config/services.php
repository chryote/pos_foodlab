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

    'discord' => [
        'error_webhook_url' => env('DISCORD_ERROR_WEBHOOK_URL'),
        'error_enabled' => filter_var(env('DISCORD_ERROR_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'error_cooldown_seconds' => (int) env('DISCORD_ERROR_COOLDOWN_SECONDS', 60),
        'error_timeout_seconds' => (float) env('DISCORD_ERROR_TIMEOUT_SECONDS', 2.0),
        'error_environments' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('DISCORD_ERROR_ENVIRONMENTS', 'production')),
        ))),
    ],

];
