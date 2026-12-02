<?php

return [
    // redis = geo index in Redis (production). database = latitude/longitude columns (dev, tests).
    'store' => env('LOCATION_STORE', 'database'),

    'redis_connection' => env('LOCATION_REDIS_CONNECTION', 'default'),

    // A position older than this is treated as offline.
    'ttl_seconds' => (int) env('LOCATION_TTL', 120),

    // Redis mode keeps the DB columns as a slow "last known" copy, written at most this often per driver.
    'db_write_interval_seconds' => (int) env('LOCATION_DB_WRITE_INTERVAL', 60),

    // Live broadcast to the rider at most this often per driver.
    'broadcast_interval_seconds' => (int) env('LOCATION_BROADCAST_INTERVAL', 1),
];
