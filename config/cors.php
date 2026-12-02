<?php

return [
    // The mobile apps do not need CORS. The React web page does when it is served from another origin.
    // Set CORS_ALLOWED_ORIGINS to a comma list (https://admin.example.com,...) in production.
    'paths' => ['api/*'],
    'allowed_methods' => ['*'],
    'allowed_origins' => array_filter(array_map('trim', explode(',', env('CORS_ALLOWED_ORIGINS', '*')))),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['*'],
    'exposed_headers' => [],
    'max_age' => 600,
    'supports_credentials' => false,
];
