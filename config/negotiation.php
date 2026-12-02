<?php

return [
    // Rider's proposed fare and driver counters must stay inside this band around the server quote.
    'min_ratio' => (float) env('NEGOTIATION_MIN_RATIO', 0.6),
    'max_ratio' => (float) env('NEGOTIATION_MAX_RATIO', 2.5),

    // How many nearest drivers see a negotiated request at once, and how long each has to bid.
    'batch_size' => (int) env('NEGOTIATION_BATCH_SIZE', 8),
    'bid_window_seconds' => (int) env('NEGOTIATION_BID_WINDOW', 90),
];
