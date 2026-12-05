<?php

return [
    // log = write what would be sent to the log (default, needs nothing). fcm = Firebase Cloud Messaging HTTP v1.
    'driver' => env('PUSH_DRIVER', 'log'),

    'fcm' => [
        'project_id' => env('FCM_PROJECT_ID'),
        // Path to the Firebase service-account JSON key. Keep it outside the repo and out of git.
        'credentials' => env('FCM_CREDENTIALS'),
        'timeout' => (int) env('FCM_TIMEOUT', 4),
        'android_channel' => 'go_rides',
    ],

    // Notification types that must wake a sleeping phone at once (heads-up).
    'high_priority_types' => ['new_ride_request', 'ride_accepted', 'driver_arrived', 'ride_cancelled', 'sos_alert', 'driver_verification_approved', 'driver_verification_rejected'],
];
