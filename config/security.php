<?php

return [
    // Brute force: failed logins per account and per IP+account before a lock
    'login_max_attempts' => (int) env('LOGIN_MAX_ATTEMPTS', 5),
    'login_lock_minutes' => (int) env('LOGIN_LOCK_MINUTES', 15),

    // GPS spoofing: a captain cannot move faster than this between two pings
    'max_driver_speed_kmh' => (int) env('MAX_DRIVER_SPEED_KMH', 250),

    // Largest JSON body accepted, in KB (uploads are limited by their own validation)
    'max_json_kb' => (int) env('MAX_JSON_KB', 256),

    // Comma separated proxy IPs or "*" (only when the app is reachable solely through the proxy)
    'trusted_proxies' => env('TRUSTED_PROXIES'),
];
