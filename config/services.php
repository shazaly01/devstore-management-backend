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

    // --- إعدادات مزود خدمة رسائل (SMS) ---
    'rasael' => [
        'username'  => env('RASAEL_USERNAME'),
        'password'  => env('RASAEL_PASSWORD'),
        'sender_id' => env('RASAEL_SENDER_ID'),
    ],

    'deepseek' => [
        'key' => env('DEEPSEEK_API_KEY'),
        'url' => env('DEEPSEEK_API_URL', 'https://api.deepseek.com/chat/completions'),
    ],

    'gemini' => [
        'key'   => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-3.5-flash-lite'),
        'url'   => env('GEMINI_API_URL', 'https://generativelanguage.googleapis.com/v1beta/interactions'),
    ],

    'whatsapp_ai' => [
        'mode'           => strtolower(trim((string) env('WHATSAPP_AI_MODE', 'deepseek'))), // deepseek | hybrid | gemini
        'fallback'       => (bool) env('WHATSAPP_AI_FALLBACK', true),
        'max_audio_mb'   => (int) env('WHATSAPP_MAX_AUDIO_MB', 5),
        'max_image_mb'   => (int) env('WHATSAPP_MAX_IMAGE_MB', 8),
        'max_doc_mb'     => (int) env('WHATSAPP_MAX_DOC_MB', 10),
        'media_ttl_secs' => (int) env('WHATSAPP_MEDIA_TTL_SECS', 180),
    ],

    'wppconnect' => [
        'base_url'    => env('WPP_BASE_URL'),
        'token'       => env('WPP_BEARER_TOKEN'),
        'admin_phone' => env('WHATSAPP_ADMIN_PHONE'),
    ],

    // --- إعدادات البوابة المركزية للواتساب (تُفعّل فقط على النسخة المركزية الخاصة بالإدارة) ---
    'whatsapp_gateway' => [
        'enabled'                  => (bool) env('WHATSAPP_GATEWAY_ENABLED', false),
        'rate_limit_per_minute'    => (int) env('WHATSAPP_GATEWAY_RATE_LIMIT', 6),
        'alert_email'              => env('WHATSAPP_GATEWAY_ALERT_EMAIL'),
        'alert_telegram_bot_token' => env('WHATSAPP_GATEWAY_ALERT_TELEGRAM_BOT_TOKEN'),
        'alert_telegram_chat_id'   => env('WHATSAPP_GATEWAY_ALERT_TELEGRAM_CHAT_ID'),
    ],

    // --- إعدادات اتصال مشروع العميل بالبوابة المركزية للواتساب ---
    'whatsapp_client' => [
        'gateway_url'    => env('WHATSAPP_GATEWAY_URL'),
        'tenant_code'    => env('WHATSAPP_TENANT_CODE'),
        'gateway_secret' => env('WHATSAPP_GATEWAY_SECRET'),
    ],

    // --- إعدادات النسخ الاحتياطي الطارئ للإكسيل (الأوفلاين) ---
    'emergency_backup' => [
        'enabled'     => env('ENABLE_EMERGENCY_EXCEL_BACKUP', PHP_OS_FAMILY === 'Windows'),
        'backup_path' => env('CRITICAL_DATA_BACKUP_PATH'),
    ],

];