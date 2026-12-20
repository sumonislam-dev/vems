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

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    | NITS GPS tracker vendor API (docs/MOBILE_APP_PLAN.md §4A.13). Polled by
    | vems:poll-vehicle-locations. The record field names are unknown until
    | the vendor confirms them; set the NITS_FIELD_* variables once known.
    | Leaving user_name empty disables polling.
    */
    'nits' => [
        'base_url' => env('NITS_BASE_URL', 'https://atom.nits.com.bd:8080/ntrack/nits_api/rscbd.php'),
        'user_name' => env('NITS_USER_NAME'),
        'timeout' => (int) env('NITS_TIMEOUT', 10),
        // Timezone the vendor uses for date/s_time/e_time and record timestamps
        'timezone' => env('NITS_TIMEZONE', 'Asia/Dhaka'),
        // Dot path to the list of records in the response; null = top-level JSON list
        // Confirmed from a live response: records are under device_details
        'records_key' => env('NITS_RECORDS_KEY', 'device_details'),
        // Confirmed from a live response: date, time, lat and lng; no speed or heading
        'fields' => [
            'latitude' => env('NITS_FIELD_LATITUDE', 'lat'),
            'longitude' => env('NITS_FIELD_LONGITUDE', 'lng'),
            'date' => env('NITS_FIELD_DATE', 'date'),
            'time' => env('NITS_FIELD_TIME', 'time'),
            'speed' => env('NITS_FIELD_SPEED'),
            'heading' => env('NITS_FIELD_HEADING'),
            // kmh or knots
            'speed_unit' => env('NITS_SPEED_UNIT', 'kmh'),
        ],
    ],

    'nominatim' => [
        'base_url' => env('NOMINATIM_BASE_URL', 'https://nominatim.openstreetmap.org'),
        // Nominatim's usage policy requires a User-Agent that identifies the
        // application and a way to contact its operator — replace the email
        // below with a real one before using this in production.
        'user_agent' => env('NOMINATIM_USER_AGENT', 'VEMS-Attendance/1.0 (admin@example.com)'),
    ],

    /*
    | Expo push notifications to the mobile app (ExpoPushChannel). Sent from
    | the queue. The access token is only needed when "enhanced push
    | security" is turned on in the Expo project. PUSH_ENABLED=false stops
    | every push; the in-app (bell) notifications are not affected.
    */
    'expo' => [
        'enabled' => (bool) env('PUSH_ENABLED', true),
        'push_url' => env('EXPO_PUSH_URL', 'https://exp.host/--/api/v2/push/send'),
        'access_token' => env('EXPO_ACCESS_TOKEN'),
        'timeout' => (int) env('EXPO_PUSH_TIMEOUT', 10),
    ],

];
