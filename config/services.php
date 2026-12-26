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
        'api_url' => env('WHATSAPP_API_URL', 'https://partnersv1.pinbot.ai/v3'),
        'api_key' => env('WHATSAPP_API_KEY'),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
        'templates' => [
            'birthday' => [
                'id' => env('WHATSAPP_BIRTHDAY_TEMPLATE_ID', '39151032'),
                'name' => env('WHATSAPP_BIRTHDAY_TEMPLATE_NAME', 'brithtemp'),
                'language' => 'en',
            ],
            'anniversary' => [
                'id' => env('WHATSAPP_ANNIVERSARY_TEMPLATE_ID', '39151033'),
                'name' => env('WHATSAPP_ANNIVERSARY_TEMPLATE_NAME', 'annitem'),
                'language' => 'en',
            ],
        ],
    ],

    'firebase' => [
        'credentials' => env('FIREBASE_CREDENTIALS', 'storage/app/firebase/firebase-credentials.json'),
    ],

];
