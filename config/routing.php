<?php

return [
    // straight_line | osrm. Any provider failure falls back to straight_line.
    'driver' => env('ROUTING_DRIVER', 'straight_line'),

    // Straight-line fallback: crow-flies distance times a road factor, at an average city speed.
    'road_factor' => (float) env('ROUTING_ROAD_FACTOR', 1.3),
    'avg_speed_kmh' => (float) env('ROUTING_AVG_SPEED_KMH', 30),

    'osrm' => [
        'base_url' => env('OSRM_BASE_URL', 'https://router.project-osrm.org'),
        'timeout' => (int) env('OSRM_TIMEOUT', 3),
    ],

    'cache_minutes' => 30,

    // Local trips above this road distance are refused (inter-governorate trips are a separate type).
    'max_local_trip_km' => (float) env('MAX_LOCAL_TRIP_KM', 80),
];
