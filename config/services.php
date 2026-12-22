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

    'salesforce' => [
        'sandbox' => [
            'auth_method' => env('SALESFORCE_SANDBOX_AUTH_METHOD', 'client_credentials'),
            'client_id' => env('SALESFORCE_SANDBOX_API_KEY'),
            'client_secret' => env('SALESFORCE_SANDBOX_CONSUMER_SECRET'),
            'url' => env('SALESFORCE_SANDBOX_BASE_URL'),
            'jwt_subject' => env('SALESFORCE_SANDBOX_JWT_SUBJECT'),
            'jwt_audience' => env('SALESFORCE_SANDBOX_JWT_AUDIENCE'),
            'jwt_private_key' => env('SALESFORCE_SANDBOX_JWT_PRIVATE_KEY'),
            'jwt_private_key_path' => env('SALESFORCE_SANDBOX_JWT_PRIVATE_KEY_PATH'),
            'visits_calendar_id' => env('SALESFORCE_SANDBOX_VISITS_CALENDAR_ID'),
            'visits_calendar_name' => env('SALESFORCE_SANDBOX_VISITS_CALENDAR_NAME', 'Visits'),
        ],
        'auth_method' => env('SALESFORCE_AUTH_METHOD', 'client_credentials'),
        'client_id' => env('SALESFORCE_API_KEY'),
        'client_secret' => env('SALESFORCE_CONSUMER_SECRET'),
        'url' => env('SALESFORCE_BASE_URL'),
        'jwt_subject' => env('SALESFORCE_JWT_SUBJECT'),
        'jwt_audience' => env('SALESFORCE_JWT_AUDIENCE', env('SALESFORCE_BASE_URL')),
        'jwt_private_key' => env('SALESFORCE_JWT_PRIVATE_KEY'),
        'jwt_private_key_path' => env('SALESFORCE_JWT_PRIVATE_KEY_PATH'),
        'visits_calendar_id' => env('SALESFORCE_VISITS_CALENDAR_ID', '023J7000000YLWi'),
        'visits_calendar_name' => env('SALESFORCE_VISITS_CALENDAR_NAME', 'Visits'),
        'timeout' => (int) env('SALESFORCE_HTTP_TIMEOUT', 30),
        'connect_timeout' => (int) env('SALESFORCE_HTTP_CONNECT_TIMEOUT', 5),
        'retry_attempts' => (int) env('SALESFORCE_HTTP_RETRY_ATTEMPTS', 3),
        'retry_delay_ms' => (int) env('SALESFORCE_HTTP_RETRY_DELAY_MS', 250),
    ],

    'product_catalogue' => [
        'endpoint' => env('PRODUCT_CATALOGUE_ENDPOINT', 'https://tcms.tamlite.co.uk/api/luxquote_data'),
        'timeout' => (int) env('PRODUCT_CATALOGUE_HTTP_TIMEOUT', 30),
        'connect_timeout' => (int) env('PRODUCT_CATALOGUE_HTTP_CONNECT_TIMEOUT', 5),
        'retry_attempts' => (int) env('PRODUCT_CATALOGUE_HTTP_RETRY_ATTEMPTS', 3),
        'retry_delay_ms' => (int) env('PRODUCT_CATALOGUE_HTTP_RETRY_DELAY_MS', 250),
    ],

    'datasheets' => [
        'endpoint' => env('DATASHEET_MERGE_ENDPOINT', 'https://tamlite.co.uk/ci_index.php/download_schedule'),
        'public_base_url' => env('DATASHEET_MERGE_PUBLIC_BASE_URL', 'https://tamlite.co.uk/pdfmerge'),
        'timeout' => (int) env('DATASHEET_MERGE_TIMEOUT', 60),
        'connect_timeout' => (int) env('DATASHEET_MERGE_CONNECT_TIMEOUT', 5),
        'retry_attempts' => (int) env('DATASHEET_MERGE_RETRY_ATTEMPTS', 3),
        'retry_delay_ms' => (int) env('DATASHEET_MERGE_RETRY_DELAY_MS', 250),
    ],

];
