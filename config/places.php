<?php

return [
    // Place search and reverse geocoding for the apps. Default is Photon (OpenStreetMap data), no API key.
    // The public Photon server is fair-use only. For real traffic self-host Photon or point this at another
    // Photon-compatible server with PLACES_BASE_URL. Any failure falls back to saved places and recent destinations.
    'base_url' => env('PLACES_BASE_URL', 'https://photon.komoot.io'),
    'timeout' => (int) env('PLACES_TIMEOUT', 3),
    'user_agent' => env('PLACES_USER_AGENT', 'GoRideHailing/1.0 (backend)'),

    // Results are limited to this box: min_lon, min_lat, max_lon, max_lat (Cairo and Giza).
    'bbox' => env('PLACES_BBOX', '30.8,29.7,31.8,30.35'),

    'min_query_length' => 2,
    'max_results' => 8,
    'search_cache_seconds' => (int) env('PLACES_SEARCH_CACHE', 600),
    'reverse_cache_seconds' => (int) env('PLACES_REVERSE_CACHE', 86400),
];
