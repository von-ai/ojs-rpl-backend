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

    // ORCID Public API (OAuth 2.0 authorization code, scope /authenticate). Kosongkan client_id/secret untuk menonaktifkan.
    'orcid' => [
        'client_id' => env('ORCID_CLIENT_ID'),
        'client_secret' => env('ORCID_CLIENT_SECRET'),
        'redirect_uri' => env('ORCID_REDIRECT_URI'),
        'sandbox' => (bool) env('ORCID_SANDBOX', false),
    ],

    // Crossref Deposit API (HTTPS POST XML 5.3.1). Nonaktif secara default; butuh keanggotaan/sponsor Crossref
    // dan DOI prefix. test_mode=true mengirim ke test.crossref.org (DOI tidak terdaftar sungguhan).
    'crossref' => [
        'enabled' => (bool) env('CROSSREF_ENABLED', false),
        'login_id' => env('CROSSREF_LOGIN_ID'),
        'login_password' => env('CROSSREF_LOGIN_PASSWORD'),
        'depositor_name' => env('CROSSREF_DEPOSITOR_NAME', 'BRIDA Kota Makassar'),
        'depositor_email' => env('CROSSREF_DEPOSITOR_EMAIL'),
        'registrant' => env('CROSSREF_REGISTRANT', 'BRIDA Kota Makassar'),
        'test_mode' => (bool) env('CROSSREF_TEST_MODE', true),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
