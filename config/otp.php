<?php

return [
    // twilio | log | null. "log" writes the code to the application log and is
    // refused in production. With no usable provider, sending fails with 503
    // and nothing is ever "verified".
    'driver' => env('OTP_DRIVER', env('TWILIO_SID') ? 'twilio' : (env('APP_ENV') === 'production' ? null : 'log')),

    'length' => 6,
    'ttl_minutes' => (int) env('OTP_TTL_MINUTES', 10),
    'max_attempts' => (int) env('OTP_MAX_ATTEMPTS', 5),
    'resend_after_seconds' => (int) env('OTP_RESEND_SECONDS', 60),

    'twilio' => [
        'sid' => env('TWILIO_SID'),
        'token' => env('TWILIO_AUTH_TOKEN'),
        'from' => env('TWILIO_FROM'),
        'messaging_service_sid' => env('TWILIO_MESSAGING_SERVICE_SID'),
    ],
];
