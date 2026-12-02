<?php

return [
    // Hex edge length in km. 1.0 gives cells of about 2.6 km2, similar to Uber's city-level hexes.
    'edge_km' => (float) env('HEX_EDGE_KM', 1.0),
    // Dynamic surge from live demand and supply per hex. Admin overrides always apply.
    'surge_enabled' => (bool) env('HEX_SURGE_ENABLED', true),
    'demand_window_min' => 10,
    // Needs at least this many open requests in a hex before any surge shows.
    'min_demand' => 3,
    // [demand/supply ratio at least, multiplier]. Highest matching step wins.
    'steps' => [[1.5, 1.2], [2.5, 1.5], [4.0, 1.8], [6.0, 2.2]],
    // Offer order follows hex rings around the pickup (nearest ring first). Off = pure distance order.
    'stats_ttl_seconds' => (int) env('HEX_STATS_TTL', 10),
    'dispatch_enabled' => (bool) env('HEX_DISPATCH_ENABLED', true),
    'dispatch_rings' => 3,
];
