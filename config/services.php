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
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'ai_image' => [
        'provider' => env('AI_IMAGE_PROVIDER', 'auto'), // auto, pollinations, aihorde
        'max_total_seconds' => (int) env('AI_IMAGE_MAX_TOTAL_SECONDS', 180),
        'oreva_catalog_lookup' => env('OREVA_CATALOG_LOOKUP', true),
        'oreva_base_url' => env('OREVA_CATALOG_URL', 'https://oreva.com.au'),
        'oreva_timeout' => (int) env('OREVA_CATALOG_TIMEOUT', 10),
    ],

    'pollinations' => [
        'api_key' => env('POLLINATIONS_API_KEY'),
        'base_url' => env('POLLINATIONS_IMAGE_URL', 'https://image.pollinations.ai/prompt'),
        'auth_base_url' => env('POLLINATIONS_AUTH_IMAGE_URL', 'https://gen.pollinations.ai/image'),
        'model' => env('POLLINATIONS_IMAGE_MODEL', 'flux'),
        'width' => (int) env('POLLINATIONS_IMAGE_WIDTH', 512),
        'height' => (int) env('POLLINATIONS_IMAGE_HEIGHT', 512),
        'timeout' => (int) env('POLLINATIONS_IMAGE_TIMEOUT', 50),
        'cooldown_seconds' => (int) env('POLLINATIONS_COOLDOWN_SECONDS', 4),
    ],

    'aihorde' => [
        'api_key' => env('AIHORDE_API_KEY', '0000000000'),
        'base_url' => env('AIHORDE_BASE_URL', 'https://aihorde.net/api/v2'),
        'width' => (int) env('AIHORDE_IMAGE_WIDTH', 512),
        'height' => (int) env('AIHORDE_IMAGE_HEIGHT', 512),
        'steps' => (int) env('AIHORDE_STEPS', 12),
        'max_wait_seconds' => (int) env('AIHORDE_MAX_WAIT_SECONDS', 25),
    ],

];
