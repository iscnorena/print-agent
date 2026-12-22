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

    /*
    | The platform's Telegram bot for printer alerts: create it with @BotFather.
    */
    'telegram' => [
        'token' => env('TELEGRAM_BOT_TOKEN'),
        'username' => env('TELEGRAM_BOT_USERNAME'),
    ],

    /*
    | Online payments (Checkout Pro, Orders API): https://www.mercadopago.com.mx/developers/panel/app
    | Webhook: https://<base domain>/api/webhook/mercadopago, event "Order". Without both, customers pay at the counter.
    */
    'mercadopago' => [
        'token' => env('MERCADOPAGO_ACCESS_TOKEN'),
        'webhook_secret' => env('MERCADOPAGO_WEBHOOK_SECRET'),
        // Where the customer lands after paying; empty: Mercado Pago's own page.
        'back_url' => env('MERCADOPAGO_BACK_URL'),
        // What the card statement says, 22 characters at most.
        'statement_descriptor' => env('MERCADOPAGO_STATEMENT_DESCRIPTOR', 'Servicio de Papeleria'),
        'expire_hours' => (int) env('MERCADOPAGO_EXPIRA_HORAS', 48),
    ],

    /*
    | Free images for the counter's "Buscar imagen": key from https://pixabay.com/api/docs/
    */
    'pixabay' => [
        'key' => env('PIXABAY_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
