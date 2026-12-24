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

    'mapbox' => [
        'token' => env('MAPBOX_TOKEN'),
    ],

    'airlabs' => [
        'key' => env('AIRLABS_API'),
    ],

    // The bearer token the OzSystems bot sends for the week's figures (/api/v1/roundup), for its weekly
    // pilot roundup (discord:pilot-roundup). Unset turns the endpoint off. The same value goes in
    // OzSystems' OZPAX_STATS_TOKEN.
    'roundup' => [
        'token' => env('OZPAX_ROUNDUP_TOKEN'),
    ],

    // The bearer token the OzSystems bot sends for /api/v1/plan-flight, for its /flight command. Unset turns the
    // endpoint off. The same value goes in the bot's OZPAX_BOT_TOKEN.
    'bot' => [
        'token' => env('OZPAX_BOT_TOKEN'),
    ],

];
