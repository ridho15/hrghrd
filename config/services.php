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

    // KPI balas cepat chat Instagram dari LRMsmm (lrmsosmed.playgo.id).
    // Kosongkan untuk menonaktifkan; KPI tetap dihitung tanpa komponen ini.
    'lrmsmm_kpi' => [
        'url' => env('LRMSMM_KPI_URL'),
        'secret' => env('LRMSMM_KPI_SECRET'),
    ],

    // Server Time Tracking (modul time-tracking/): notifikasi absen masuk/pulang
    // untuk komputer bersama & sinkronisasi karyawan. Kosongkan untuk menonaktifkan.
    'time_tracking' => [
        'url' => env('TIME_TRACKING_URL'),
        'public_url' => env('TIME_TRACKING_PUBLIC_URL'),
        'secret' => env('TIME_TRACKING_SECRET'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'hrgroup' => [
        'enabled' => env('HRG_ENABLED', true),
        'show_sso_button' => env('HRG_SHOW_SSO_BUTTON', false),
        'issuer' => env('HRG_ISSUER', 'http://localhost:8080/realms/hrgroup'),
        'client_id' => env('HRG_CLIENT_ID', 'hrg-hrd'),
        'client_secret' => env('HRG_CLIENT_SECRET'),
        'redirect_uri' => env('HRG_REDIRECT_URI', 'http://localhost:8000/auth/hr-group/callback'),
        'sync_enabled' => env('HRG_SYNC_ENABLED', true),
        'portal_url' => env('HRG_PORTAL_URL'),
        'sync_secret' => env('HRG_SYNC_SECRET'),
        'dailydose_url' => env('HRG_DAILYDOSE_URL'),
        'dailydose_secret' => env('HRG_DAILYDOSE_SECRET'),
    ],


    // AI pemeriksa foto/video buka-tutup tempat usaha (Google Gemini). Kunci diisi di .env, jangan di-commit.
    'gemini' => [
        'key' => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-2.5-flash'),
    ],

    // Agent Lorium: menerima laporan anomali buka/tutup tempat usaha untuk diteruskan ke grup,
    // dan mengirim balik foto bukti. Pesan ditandatangani HMAC (X-HRG-Timestamp/Signature).
    'lorium' => [
        'webhook_url' => env('LORIUM_WEBHOOK_URL'),
        'secret' => env('LORIUM_WEBHOOK_SECRET'),
    ],

];
