<?php

return [
    'share_hours' => (int) env('TRIP_SHARE_HOURS', 12),
    // Public base for contact links. Default is the API view; point it at a web page once one exists.
    'share_base_url' => env('TRIP_SHARE_BASE_URL'),
    'max_contacts' => 5,
    // Shown to the user after SOS. Egypt: police 122, ambulance 123.
    'emergency_numbers' => ['police' => '122', 'ambulance' => '123'],
];
