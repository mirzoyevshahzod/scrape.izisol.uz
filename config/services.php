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

    'resend' => [
        'key' => env('RESEND_KEY'),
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

    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'daily_files_bot_token' => env('TELEGRAM_SCRAPING_BOT_TOKEN'),
        // kunlik holat va har soatlik CRM import hisobotlari shu chatga (daily_files_bot_token boti orqali)
        'report_chat_id' => env('TELEGRAM_REPORT_CHAT_ID', '7510409703'),
    ],

    'checkpoint_scraper' => [
        'api_key' => env('CHECKPOINT_SCRAPER_API_KEY'),
        // "Ngrok'ga yuborish" sahifasida domen saqlanmagan bo'lsa ishlatiladi
        'url' => env('CHECKPOINT_SCRAPER_URL'),
    ],

    'warehouse' => [
        'base_url' => env('WAREHOUSE_BASE_URL', 'https://warehouse.izisol.uz'),
        'email' => env('WAREHOUSE_EMAIL'),
        'password' => env('WAREHOUSE_PASSWORD'),
    ],
];
