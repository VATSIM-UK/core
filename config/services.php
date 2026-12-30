<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Stripe, Mailgun, SparkPost and others. This file provides a sane
    | default location for this type of information, allowing packages
    | to have a conventional place to find your various credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
    ],

    'ses' => [
        'key' => env('SES_KEY'),
        'secret' => env('SES_SECRET'),
        'region' => 'us-east-1',
    ],

    'sparkpost' => [
        'secret' => env('SPARKPOST_SECRET'),
    ],

    'stripe' => [
        'model' => App\Models\Mship\Account::class,
        'key' => env('STRIPE_KEY'),
        'secret' => env('STRIPE_SECRET'),
    ],

    'teamspeak' => [
        'host' => env('TS_HOST'),
        'username' => env('TS_USER'),
        'password' => env('TS_PASS'),
        'port' => env('TS_PORT'),
        'query_port' => env('TS_QUERY_PORT'),
    ],

    'discord' => [
        'guild_id' => env('DISCORD_GUILD_ID', null),
        'token' => env('DISCORD_TOKEN', null),
        'client_id' => env('DISCORD_CLIENT', null),
        'client_secret' => env('DISCORD_SECRET', null),
        'redirect_uri' => env('DISCORD_REDIRECT_URI', null),
        'base_discord_uri' => env('DISCORD_API_BASE', 'https://discord.com/api/v10'),
        'suspended_member_role_id' => env('DISCORD_SUSPENDED_MEMBER_ROLE_ID', '1511158845987229737'),
        'training_alerts_channel_id' => env('DISCORD_TRAINING_ALERTS_CHANNEL_ID', null),
        'critical_alerts_channel_id' => env('DISCORD_CRITICAL_ALERTS_CHANNEL_ID', '1572681448220000377'),
        'technology_role_id' => env('DISCORD_TECHNOLOGY_ROLE_ID', '705514418049384559'),
        'booster_role_id' => env('DISCORD_BOOSTER_ROLE_ID', '740539876889591878'),
        'enroute_controller_role_id' => env('DISCORD_ENROUTE_CONTROLLER_ROLE_ID', '742094602760224800'),
        'honeypot_channel_id' => env('DISCORD_HONEYPOT_CHANNEL_ID', '1518675437973409854'),
        'moderators_chat_channel_id' => env('DISCORD_MODERATORS_CHANNEL_ID', '705818062871330818'),
    ],

    'google' => [
        'maps' => [
            'jsapi' => env('MAPS_API_KEY', ''),
        ],
    ],

    'ukcp' => [
        'url' => env('UKCP_URL', 'https://ukcp.vatsim.uk'),
        'key' => env('UKCP_KEY'),
    ],

    'chartfox' => [
        'public_token' => env('CHARTFOX_PUBLIC_TOKEN'),
    ],

    'vatsim-net' => [
        'webhook' => [
            'key' => env('VATSIM_NET_WEBHOOK_KEY', ''),
        ],
        'api' => [
            'base' => env('VATSIM_API_BASE', 'https://api.vatsim.net/api/'),
            'key' => env('VATSIM_API_KEY', ''),
        ],
        'datafeed' => [
            'url' => env('VATSIM_DATA_FEED', 'https://data.vatsim.net/v3/vatsim-data.json'),
        ],
        'connect' => [
            'base' => env('VATSIM_OAUTH_BASE', 'https://auth.vatsim.net'),
            'id' => env('VATSIM_OAUTH_CLIENT'),
            'secret' => env('VATSIM_OAUTH_SECRET'),
            'scopes' => explode(',', env('VATSIM_OAUTH_SCOPES', '')),
        ],
        'bookings' => [
            'url' => env('VATSIM_NET_BOOKINGS_URL', 'https://atc-bookings.vatsim.net/api'),
            'key' => env('VATSIM_NET_BOOKINGS_KEY', ''),
        ],
    ],

    'gander-oceanic' => [
        'api' => [
            'base' => env('GANDER_OCEANIC_API_BASE', 'https://ganderoceanic.ca/api'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | VATSIM UK Hosted Services
    |--------------------------------------------------------------------------
    */

    'community' => [
        'database' => env('COMMUNITY_DATABASE'),
    ],

    'docs' => [
        'url' => 'https://docs.vatsim.uk',
    ],

    'cts' => [
        'database' => env('CTS_DATABASE'),
    ],

    'helpdesk' => [
        'connection' => env('HELPDESK_DB_CONNECTION', 'mysql'),
        'database' => env('HELPDESK_DATABASE'),
    ],

    'moodle' => [
        'database' => env('MOODLE_DATABASE'),
        'oauth_issuer_id' => env('MOODLE_OAUTH_ISSUER_ID'),
        's1_official_from' => env('MOODLE_S1_OFFICIAL_FROM'),

        /*
        | Moodle quiz IDs for each theory exam level
        |
        | Each value must be the Moodle quiz ID (mdl_quiz.id) for that exam. If it is left 'null' it won't be synced from moodle.
        */
        'theory_exams' => [
            'S1' => 3153, // Former mock exam; requires an official start time.
            'S2' => 3152,
            'S3' => env('MOODLE_S3_ENABLED', false) ? 3148 : null,
            'C1' => env('MOODLE_C1_ENABLED', false) ? 3154 : null,

            // Heathrow S1 (3149) remains under manual TGI control.
            'EGLL_GMC' => 3150, // S2 GMP/GMC
            'EGLL_AIR' => 749,
            'EGLL_APC' => 807,

            'P1' => 167, // Theory Content Exam
            'P2' => 170, // Theory Exam
            'P3' => 225, // P3 Theory Exam
            'P4' => 244, // P4 Theory Exam
        ],
    ],

];
