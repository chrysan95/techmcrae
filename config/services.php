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

    'face' => [
        'url'                 => env('FACE_SERVICE_URL', 'http://face:8000'),
        'token'               => env('FACE_SERVICE_TOKEN'),
        'timeout'             => (int) env('FACE_SERVICE_TIMEOUT', 20),
        'match_max_distance'  => (float) env('FACE_MATCH_MAX_DISTANCE', 0.60),
        'same_person_min_sim' => (float) env('FACE_SAME_PERSON_MIN_SIM', 0.30),
        'front_max_yaw'       => (float) env('FACE_FRONT_MAX_YAW', 0.12),
        'turn_min_yaw'        => (float) env('FACE_TURN_MIN_YAW', 0.15),
        'min_face_ratio'      => (float) env('FACE_MIN_FACE_RATIO', 0.12),
        'challenge_ttl'       => (int) env('FACE_CHALLENGE_TTL', 90),
        'enroll_frames'       => 3,
    ],

    'office' => [
        'geofence'       => (bool) env('OFFICE_GEOFENCE_ENABLED', true),
        'lat'            => (float) env('OFFICE_LAT', -6.1754),
        'lng'            => (float) env('OFFICE_LNG', 106.8272),
        'radius_m'       => (int) env('OFFICE_RADIUS_M', 300),
        'max_accuracy_m' => (int) env('OFFICE_MAX_ACCURACY_M', 200),
    ],

];
