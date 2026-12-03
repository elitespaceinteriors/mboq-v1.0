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

    'meta_marketing' => [
        'app_secret' => env('META_APP_SECRET'),
        'webhook_verify_token' => env('META_WEBHOOK_VERIFY_TOKEN'),
        'enabled' => filter_var(env('META_TEST_ENABLED', false), FILTER_VALIDATE_BOOL),
        'access_token' => env('META_TEST_ACCESS_TOKEN'),
        'test_company' => env('META_TEST_COMPANY', 'elite'),
        'test_phone_number_id' => env('META_TEST_PHONE_NUMBER_ID'),
        'waba_id' => env('META_TEST_WABA_ID'),
        'graph_version' => env('META_GRAPH_VERSION'),
        'recipients' => env('META_TEST_RECIPIENTS', ''),
    ],

    'google_contacts' => [
        'client_id' => env('GOOGLE_CONTACTS_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CONTACTS_CLIENT_SECRET'),
        'redirect_uri' => env('GOOGLE_CONTACTS_REDIRECT_URI'),
        'encryption_key' => env('MARKETING_ENCRYPTION_KEY'),
        'schedule_id' => env('GOOGLE_CONTACTS_SCHEDULE_ID'),
        'job_secret' => env('MARKETING_JOB_SECRET'),
    ],

];
