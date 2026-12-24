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

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-3.5-flash-lite'),
        'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
        'timeout' => (int) env('GEMINI_TIMEOUT', 45),
    ],

    'presensi_internal' => [
        'base_url' => env('PRESENSI_INTERNAL_URL', 'http://127.0.0.1:8001/api/v1'),
        'token' => env('PRESENSI_INTERNAL_TOKEN'),
        'timeout' => (int) env('PRESENSI_INTERNAL_TIMEOUT', 30),
    ],

    'presensi_migration' => [
        'token' => env('PRESENSI_MIGRATION_TOKEN'),
    ],

    'attendance_api' => [
        'secret' => env('ATTENDANCE_SHARED_SECRET'),
        'source_uuid' => env('PRESENSI_API_SOURCE_UUID'),
    ],

    'web_push' => [
        'public_key' => env('WEB_PUSH_PUBLIC_KEY'),
        'private_key' => env('WEB_PUSH_PRIVATE_KEY'),
        'subject' => env('WEB_PUSH_SUBJECT', 'mailto:admin@yifang.co.id'),
    ],

];
