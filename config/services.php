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

    // SYSNAC's own Razorpay account, for clinics paying their subscription online.
    // Separate from each clinic's account, which collects patient payments.
    'sysnac_razorpay' => [
        'key_id' => env('SYSNAC_RAZORPAY_KEY_ID'),
        'key_secret' => env('SYSNAC_RAZORPAY_KEY_SECRET'),
        'webhook_secret' => env('SYSNAC_RAZORPAY_WEBHOOK_SECRET'),
    ],

    // SYSNAC's self-hosted UPI Gateway (INR plans). Preferred over Razorpay when set.
    'upi_gateway' => [
        'base_url' => env('UPI_GATEWAY_URL'),
        'api_key' => env('UPI_GATEWAY_API_KEY'),
        'api_secret' => env('UPI_GATEWAY_API_SECRET'),
        'webhook_secret' => env('UPI_GATEWAY_WEBHOOK_SECRET'),
        // Sandbox "paid" orders activate real plans only when this is true. Keep it false in production.
        'allow_test' => (bool) env('UPI_GATEWAY_ALLOW_TEST', false),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
