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

    'clerk' => [
        // e.g. https://your-app.clerk.accounts.dev (the "iss" claim of session tokens)
        'issuer' => env('CLERK_ISSUER'),

        // Optional PEM public key (Clerk dashboard > API keys > JWT public key).
        // When set, tokens are verified without fetching the JWKS over the network.
        'jwt_key' => env('CLERK_JWT_KEY'),

        // Allowed values of the "azp" claim (the frontend origins).
        'authorized_parties' => array_values(array_filter(array_map('trim', explode(',', (string) env('FRONTEND_URL', 'http://localhost:3000'))))),

        'leeway' => (int) env('CLERK_CLOCK_SKEW', 5),

        'jwks_cache_ttl' => 3600,
    ],

    // The office's monitoring bot (App\Services\TelegramAlert): failed jobs
    // and stopped queue workers. Empty = no alerts.
    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'chat_id' => env('TELEGRAM_CHAT_ID'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
