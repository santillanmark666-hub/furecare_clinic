<?php

return [

    /*
    | SMS provider: "log" in development and tests (nothing is sent),
    | "semaphore" in production.
    */
    'sms' => [
        'provider' => env('SMS_PROVIDER', 'log'),
        'semaphore' => [
            'api_url' => env('SEMAPHORE_API_URL', 'https://api.semaphore.co/api/v4'),
            // Normally entered in Settings → SMS and reminders (stored encrypted). This is a fallback.
            'api_key' => env('SEMAPHORE_API_KEY'),
            // Price of one credit in centavos, for the monthly budget (P0.56 incl. VAT, December 2026).
            'credit_cost_centavos' => (int) env('SEMAPHORE_CREDIT_CENTAVOS', 56),
        ],
    ],

    /*
    | Uploaded files. "private" is a local disk outside public/ whose files the
    | app encrypts itself. An S3-compatible disk with server-side encryption can
    | be used instead; set ATTACHMENTS_ENCRYPT=false only for such a disk.
    */
    'files' => [
        'disk' => env('FILESYSTEM_DISK', 'private'),
        'encrypt' => (bool) env('ATTACHMENTS_ENCRYPT', true),
        'chunk_bytes' => 1024 * 1024,
        'signed_url_minutes' => 5,
    ],

    'access_log' => [
        // Set ACCESS_LOG_TRIGGERS=false only on a host that refuses CREATE TRIGGER.
        // The hash chain (php artisan accesslog:verify) still detects tampering.
        'create_triggers' => (bool) env('ACCESS_LOG_TRIGGERS', true),
    ],

    // Owner portal (SPEC 6.10). Off until the clinic decides to offer it; staff see no portal buttons while off.
    'owner_portal' => (bool) env('OWNER_PORTAL_ENABLED', false),

    // Typed-in lab panels (values per test, compare over time). Off: lab results are uploaded as
    // "Lab report" files instead. Panels entered earlier stay visible either way.
    'lab_panels' => (bool) env('LAB_PANELS_ENABLED', false),

    'clinic' => [
        'facebook' => env('CLINIC_FACEBOOK_URL', 'https://www.facebook.com/FurcareVetClinic'),
    ],

    'auth' => [
        'max_failed_logins' => 5,
        'lockout_minutes' => 15,
        'default_session_timeout_minutes' => 1440, // 24 hours: staff stay signed in all day
    ],

    /*
    | On shared hosting with no Supervisor, the scheduler starts
    | queue:work --stop-when-empty every minute (SPEC 2.2).
    */
    'queue' => [
        'run_from_scheduler' => (bool) env('QUEUE_RUN_FROM_SCHEDULER', false),
    ],

    // Admins must set up two-step login before using the app (SPEC 2). Keep this true on a live site;
    // it can be switched off with REQUIRE_ADMIN_TWO_FACTOR=false while trying the system locally.
    'require_admin_two_factor' => (bool) env('REQUIRE_ADMIN_TWO_FACTOR', true),
];
