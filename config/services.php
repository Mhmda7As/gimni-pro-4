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
    'whatsapp' => [
        'version' => env('WHATSAPP_API_VERSION', 'v21.0'),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
        'access_token' => env('WHATSAPP_ACCESS_TOKEN'),
        'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),
        'app_secret' => env('WHATSAPP_APP_SECRET'),
        'sandbox' => env('WHATSAPP_SANDBOX', true),
        'interactive_send_mode' => strtolower(trim((string) env('WHATSAPP_INTERACTIVE_SEND_MODE', 'direct'))),
        'connect_timeout' => max(1, min(15, (int) env('WHATSAPP_CONNECT_TIMEOUT', 3))),
        'timeout' => max(1, min(30, (int) env('WHATSAPP_TIMEOUT', 6))),
        'idempotency_ttl' => max(3600, (int) env('WHATSAPP_OUTBOUND_IDEMPOTENCY_TTL', 86400)),
        'turn_retry_budget_seconds' => max(4, min(20, (int) env('WHATSAPP_TURN_RETRY_BUDGET_SECONDS', 12))),
        'session_idle_minutes' => max(10, (int) env('WHATSAPP_SESSION_IDLE_MINUTES', 45)),
        'reminder_timezone' => (string) env('WHATSAPP_REMINDER_TIMEZONE', 'Asia/Istanbul'),
        'template_reminder_name' => env('WHATSAPP_TEMPLATE_REMINDER_NAME') ?: null,
        'template_cancellation_name' => env('WHATSAPP_TEMPLATE_CANCELLATION_NAME') ?: null,
        'template_booking_confirm_name' => env('WHATSAPP_TEMPLATE_BOOKING_CONFIRM_NAME') ?: null,
        'template_phone_notice_name' => env('WHATSAPP_TEMPLATE_PHONE_NOTICE_NAME') ?: null,
        'template_lang' => (string) env('WHATSAPP_TEMPLATE_LANG', 'ar'),
    ],

];
