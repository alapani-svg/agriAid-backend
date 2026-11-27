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

    // Used by HarvestPhotoVerificationService to AI-verify harvest photos against declared quantities.
    'openai' => [
        'api_key' => env('OPENAI_API_KEY'),
        'vision_model' => env('OPENAI_VISION_MODEL', 'gpt-4o-mini'),
    ],

    // Store checkout payments (MTN MoMo / Orange Money). "simulated" moves no money.
    'mobile_money' => [
        'driver' => env('MOBILE_MONEY_DRIVER', 'simulated'),
        // HMAC secret for provider callbacks; the webhook refuses all calls while unset.
        'webhook_secret' => env('MOBILE_MONEY_WEBHOOK_SECRET'),
        // Minutes a buyer has to approve the payment before the goods are released.
        'payment_window_minutes' => (int) env('MOBILE_MONEY_PAYMENT_WINDOW_MINUTES', 15),
    ],

];
