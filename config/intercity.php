<?php

return [
    // formula = price from distance and time with the same fare formula as in-city trips (default).
    // route   = the fixed price stored on the route (old behaviour).
    // max     = whichever is higher, so the stored price works as a minimum.
    'pricing' => env('INTERCITY_PRICING', 'formula'),

    // Road speed used when the routing provider gives no duration, and for stored distances.
    'avg_speed_kmh' => (float) env('INTERCITY_AVG_SPEED_KMH', 70),

    // Below this the trip is an in-city trip, above this we refuse (a data or coordinate mistake).
    'min_km' => (float) env('INTERCITY_MIN_KM', 30),
    'max_km' => (float) env('INTERCITY_MAX_KM', 1500),

    // Egypt bounding box for a free destination: min_lat, max_lat, min_lng, max_lng.
    'bbox' => [21.9, 31.7, 24.6, 37.0],
];
