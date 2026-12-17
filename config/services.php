<?php

return [

    'razorpay' => [
        'key' => env('RAZORPAY_KEY_NEW'),
        'secret' => env('RAZORPAY_SECRET_NEW'),
    ],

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

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'firebase' => [
        'credentials' => env('FIREBASE_CREDENTIALS'),
    ],

    'razorpay' => [
        'axis_key' => env('RAZORPAY_KEY'),
        'axis_secret' => env('RAZORPAY_SECRET'),
        'key' => env('RAZORPAY_KEY_NEW'),
        'secret' => env('RAZORPAY_SECRET_NEW'),
    ],

    'clubman' => [
        'token_url' => env('CLUBMAN_TOKEN_URL', 'https://ccfcmemberdata.in/token'),
        'member_lookup_url' => env(
            'CLUBMAN_MEMBER_LOOKUP_URL',
            'https://ccfcmemberdata.in/api/MemberLookup'
        ),
        'member_profile_url' => env(
            'CLUBMAN_MEMBER_PROFILE_URL',
            'https://ccfcmemberdata.in/Api/MemberProfile'
        ),
        'username' => env('CLUBMAN_USERNAME', 'CCFC'),
        'password' => env('CLUBMAN_PASSWORD'),
        'token' => env('CLUBMAN_API_TOKEN'),
        // Clubman's server currently omits the issuer chain required by PHP/cURL.
        // Keep this configurable so verification can be re-enabled once fixed upstream.
        'verify_ssl' => env('CLUBMAN_VERIFY_SSL', false),
        'timeout' => env('CLUBMAN_TIMEOUT', 15),
        'connect_timeout' => env('CLUBMAN_CONNECT_TIMEOUT', 5),
        'monthly_balance_url' => env(
            'CLUBMAN_MONTHLY_BALANCE_URL',
            'https://ccfcmemberdata.in/api/MemberMonthlyBalance/'
        ),
        'monthly_balance_from_date' => env('CLUBMAN_MONTHLY_BALANCE_FROM_DATE', '01-apr-2020'),
        'payment_lookup_url' => env('CLUBMAN_PAYMENT_LOOKUP_URL', 'https://ccfcmemberdata.in/Api/MemberTransactionMonthly/POST'),
        'payment_voucher_lookup_url' => env('CLUBMAN_PAYMENT_VOUCHER_LOOKUP_URL', 'https://ccfcmemberdata.in/api/Payment'),
        'payment_lookup_month_format' => env('CLUBMAN_PAYMENT_LOOKUP_MONTH_FORMAT', 'F-Y'),
        // Confirm these fields against your Clubman transaction response.
        'payment_lookup_reference_fields' => ['VoucherNo', 'InstrumentNo'],
        'payment_lookup_amount_fields' => ['Amount', 'CreditAmount', 'Credit'],
        'payment_posting_url' => env(
            'CLUBMAN_PAYMENT_POSTING_URL',
            'https://ccfcmemberdata.in/api/Payment'
        ),
    ],

];
