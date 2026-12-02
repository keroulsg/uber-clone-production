<?php

return [
    'timezone' => 'Africa/Cairo',

    // Time-based surcharges applied by the server (rates come from the peak_surcharge_rate and
    // night_surcharge_rate settings). Windows are local Cairo time, HH:MM.
    'night_window' => ['22:00', '06:00'],
    'peak_windows' => [['07:00', '10:00'], ['16:00', '19:00']],
    'max_surge' => (float) env('PRICING_MAX_SURGE', 3.0),
    'time_surcharges_enabled' => (bool) env('PRICING_TIME_SURCHARGES', true),
];
