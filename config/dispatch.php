<?php

return [
    // How long a driver has to answer one offer before it expires and the next driver is tried.
    'offer_ttl_seconds' => (int) env('DISPATCH_OFFER_TTL', 60),

    // Max drivers offered one ride, and how long we keep searching before cancelling it.
    'max_offers_per_ride' => (int) env('DISPATCH_MAX_OFFERS', 10),
    'search_window_seconds' => (int) env('DISPATCH_SEARCH_WINDOW', 300),

    // When nobody is eligible right now, look again after this many seconds.
    'retry_interval_seconds' => (int) env('DISPATCH_RETRY_INTERVAL', 15),

    'search_radius_km' => (float) env('DISPATCH_RADIUS_KM', 50),

    'queue' => env('DISPATCH_QUEUE', 'dispatch'),

    // Send the first offer right after the booking response instead of waiting for the queue worker to pick it up.
    'after_response' => (bool) env('DISPATCH_AFTER_RESPONSE', true),
];
