<?php

return [
    /*
    |--------------------------------------------------------------------------
    | SMS provider
    |--------------------------------------------------------------------------
    |
    | log   = write the message to the application log and send nothing (development)
    | twilio = real SMS through Twilio (needs TWILIO_SID, TWILIO_AUTH_TOKEN and a sender)
    | none  = no provider: sending fails with a 503 instead of pretending it worked
    |
    | The OTP driver still decides where login codes go; this is the provider the code
    | actually travels through, and the one any other SMS (safety alerts, receipts) uses.
    |
    */
    'driver' => env('SMS_DRIVER', env('OTP_DRIVER', 'none')),

    'twilio' => [
        'sid' => env('TWILIO_SID'),
        'token' => env('TWILIO_AUTH_TOKEN'),
        'from' => env('TWILIO_FROM'),
        'messaging_service_sid' => env('TWILIO_MESSAGING_SERVICE_SID'),
    ],

    // Shown to the user in the SMS. Keep it short: every character is billed.
    'app_name' => env('APP_NAME', 'Go'),
];
